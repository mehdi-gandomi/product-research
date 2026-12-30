<?php

namespace App\Modules\TamasYar;

use App\Modules\TamasYar\Contracts\CustomerDirectory;
use App\Modules\TamasYar\Contracts\TeamDirectory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tamas Yar (تماس‌یار): missed-call follow-up beside the order core.
 *
 * Phase 1 is intake + queue only: a signed Issabel/Asterisk webhook
 * (CDR-shaped payloads are adapted here), CSV import, manual panel entry
 * and a local simulator all land in one deduped follow-up queue with
 * priority, an SLA deadline, a next action and a due time. Nothing is
 * sent to the caller in this phase; templates are stored for phase 2.
 *
 * Webhook contract: POST /hooks/calls/{shop} with headers
 * X-Tamas-Timestamp (unix seconds, ±5 minutes) and X-Tamas-Signature:
 * "sha256=".hash_hmac('sha256', timestamp.'.'.rawBody, secret). The
 * secret lives in the panel as an encrypted setting per shop;
 * TAMASYAR_WEBHOOK_SECRET in .env is only a self-hosted fallback. The
 * module toggle defaults off for existing shops, so order and webhook
 * behaviour is unchanged until a shop turns it on.
 *
 * Extractable module: everything lives under app/Modules/TamasYar with
 * tamasyar_* tables and soft references only (customer/assignee/order
 * ids, no foreign keys into host tables). The host is reached solely
 * through the contracts in Contracts/ (customer lookup, team, and —
 * from phase 2 — order creation and messaging), bound to host adapters
 * in config/tamasyar.php. See docs/module-extraction-fa.md.
 */
class TamasYar
{
    public const MODULE_KEY = 'module.tamasyar';

    public const STATUSES = ['new', 'in_progress', 'called', 'recovered', 'converted', 'closed'];

    public const OPEN_STATUSES = ['new', 'in_progress', 'called'];

    public const SOURCES = ['webhook', 'csv', 'manual', 'simulator'];

    public const TEMPLATE_CHANNELS = ['sms', 'whatsapp', 'telegram', 'bale'];

    public const TIMESTAMP_TOLERANCE = 300;

    private ?CustomerDirectory $customers;

    private ?TeamDirectory $team;

    public function __construct(public readonly int $shop, ?CustomerDirectory $customers = null, ?TeamDirectory $team = null)
    {
        $this->customers = $customers ?? (app()->bound(CustomerDirectory::class) ? app(CustomerDirectory::class) : null);
        $this->team = $team ?? (app()->bound(TeamDirectory::class) ? app(TeamDirectory::class) : null);
    }

    /** Own tables only, always scoped to the shop. */
    private function rows(string $table)
    {
        return DB::table('tamasyar_'.$table)->where('shop_id', $this->shop);
    }

    private function add(string $table, array $values): int
    {
        return DB::table('tamasyar_'.$table)->insertGetId(['shop_id' => $this->shop] + $values);
    }

    private function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['tamasyar' => $message]);
        }
    }

    public function enabled(): bool
    {
        return $this->setting(self::MODULE_KEY) === '1';
    }

    public function setEnabled(bool $enabled): void
    {
        $this->putSetting(self::MODULE_KEY, $enabled ? '1' : '0');
    }

    private function setting(string $key): ?string
    {
        return $this->rows('settings')->where('key', $key)->value('value');
    }

    private function putSetting(string $key, string $value): void
    {
        DB::table('tamasyar_settings')->updateOrInsert(
            ['shop_id' => $this->shop, 'key' => $key],
            ['value' => $value]
        );
    }

    // ---- Policy: dedupe window, SLA, business hours ----

    /** Same number again within this many hours merges into one row. */
    public function dedupeWindowHours(): int
    {
        return max(1, (int) ($this->setting('tamasyar.dedupe_window_hours') ?? 24));
    }

    /** Minutes from the call (or from opening) to the SLA deadline. */
    public function slaMinutes(): int
    {
        return max(1, (int) ($this->setting('tamasyar.sla_minutes') ?? 30));
    }

    public function businessStart(): string
    {
        return $this->validTime($this->setting('tamasyar.business_start')) ?? '09:00';
    }

    public function businessEnd(): string
    {
        return $this->validTime($this->setting('tamasyar.business_end')) ?? '21:00';
    }

    /** Carbon dayOfWeek values (0 = Sunday … 6 = Saturday); Friday off. */
    public function businessDays(): array
    {
        $days = array_filter(array_map('intval', explode(',', $this->setting('tamasyar.business_days') ?? '0,1,2,3,4,6')),
            fn (int $day) => $day >= 0 && $day <= 6);

        return $days === [] ? [0, 1, 2, 3, 4, 6] : array_values($days);
    }

    public function savePolicy(int $dedupeWindowHours, int $slaMinutes, string $businessStart, string $businessEnd, array $businessDays): void
    {
        $this->check($businessEnd > $businessStart, __('tamasyar::tamasyar.errors.business_hours'));
        $this->putSetting('tamasyar.dedupe_window_hours', (string) $dedupeWindowHours);
        $this->putSetting('tamasyar.sla_minutes', (string) $slaMinutes);
        $this->putSetting('tamasyar.business_start', $businessStart);
        $this->putSetting('tamasyar.business_end', $businessEnd);
        $this->putSetting('tamasyar.business_days', implode(',', $businessDays));
    }

    private function validTime(?string $value): ?string
    {
        return $value !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value) ? $value : null;
    }

    // ---- Webhook secret (encrypted panel setting, env fallback) ----

    public function secret(): ?string
    {
        $cipher = $this->setting('tamasyar.webhook');
        if ($cipher !== null) {
            try {
                $settings = json_decode(Crypt::decryptString($cipher), true) ?: [];

                return ! empty($settings['secret']) ? (string) $settings['secret'] : null;
            } catch (DecryptException) {
                return null;
            }
        }
        $secret = config('tamasyar.webhook_secret');

        return ! empty($secret) ? (string) $secret : null;
    }

    public function configured(): bool
    {
        return $this->secret() !== null;
    }

    /** Save (or, with null, clear) the panel secret, encrypted at rest. */
    public function saveSecret(?string $secret): void
    {
        if ($secret === null || trim($secret) === '') {
            $this->rows('settings')->where('key', 'tamasyar.webhook')->delete();

            return;
        }
        $this->putSetting('tamasyar.webhook', Crypt::encryptString(
            json_encode(['secret' => trim($secret)], JSON_THROW_ON_ERROR)
        ));
    }

    public static function signature(string $secret, string $timestamp, string $rawBody): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }

    public function verify(string $timestamp, string $signature, string $rawBody): bool
    {
        $secret = $this->secret();
        if ($secret === null || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(now()->timestamp - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return false;
        }

        return hash_equals(self::signature($secret, $timestamp, $rawBody), $signature);
    }

    // ---- Numbers and business-hours due times ----

    /** Iranian number in local form (09… / 0…), or null when unusable. */
    public static function normalizeNumber(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        // "Name" <0912…> caller-id form from Asterisk.
        if (preg_match('/<([^>]+)>/', $raw, $match)) {
            $raw = $match[1];
        }
        $digits = strtr(trim($raw), array_flip(array_combine(range(0, 9),
            preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY))));
        $digits = strtr($digits, array_flip(array_combine(range(0, 9),
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY))));
        $digits = preg_replace('/[\s\-()]/', '', $digits);
        if (str_starts_with($digits, '+98')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '0098')) {
            $digits = '0'.substr($digits, 4);
        } elseif (preg_match('/^98[0-9]{10}$/D', $digits)) {
            $digits = '0'.substr($digits, 2);
        } elseif (preg_match('/^9[0-9]{9}$/D', $digits)) {
            $digits = '0'.$digits;
        }

        return preg_match('/^0[0-9]{9,10}$/D', $digits) ? $digits : null;
    }

    public function inBusinessHours(Carbon $at): bool
    {
        return in_array($at->dayOfWeek, $this->businessDays(), true)
            && $at->format('H:i') >= $this->businessStart()
            && $at->format('H:i') < $this->businessEnd();
    }

    /** First business opening at or after $at. */
    public function nextOpening(Carbon $at): Carbon
    {
        $candidate = $at->copy()->setTimeFromTimeString($this->businessStart());
        if ($candidate->lessThan($at)) {
            $candidate->addDay();
        }
        while (! in_array($candidate->dayOfWeek, $this->businessDays(), true)) {
            $candidate->addDay();
        }

        return $candidate;
    }

    /**
     * [due_at, sla_due_at] for a call at $calledAt. Inside business hours
     * both are the call plus the SLA; outside, the next action is due at
     * the next opening and the SLA runs from that opening.
     */
    public function dueTimes(Carbon $calledAt): array
    {
        if ($this->inBusinessHours($calledAt)) {
            $due = $calledAt->copy()->addMinutes($this->slaMinutes());

            return [$due, $due->copy()];
        }
        $opening = $this->nextOpening($calledAt);

        return [$opening, $opening->copy()->addMinutes($this->slaMinutes())];
    }

    // ---- Intake ----

    /**
     * Adapt an Issabel/Asterisk CDR-shaped payload (or our canonical one)
     * to intake fields. Null means "not a missed call" (answered), so the
     * webhook acknowledges and stores nothing.
     */
    public static function fromWebhook(array $payload): ?array
    {
        $disposition = strtoupper(trim((string) ($payload['disposition'] ?? '')));
        if ($disposition === 'ANSWERED') {
            return null;
        }
        $caller = $payload['caller_number'] ?? $payload['src'] ?? $payload['callerid']
            ?? $payload['from'] ?? $payload['clid'] ?? null;
        $name = $payload['caller_name'] ?? $payload['cnam'] ?? null;
        if ($name === null && is_string($caller) && preg_match('/^"?([^"<]+?)"?\s*</', $caller, $match)) {
            $name = trim($match[1]);
        }

        return [
            'caller_number' => is_scalar($caller) ? (string) $caller : null,
            'caller_name' => is_scalar($name) ? (string) $name : null,
            'external_id' => isset($payload['external_id']) ? (string) $payload['external_id']
                : (isset($payload['uniqueid']) ? (string) $payload['uniqueid']
                : (isset($payload['linkedid']) ? (string) $payload['linkedid'] : null)),
            'called_at' => $payload['called_at'] ?? $payload['calldate'] ?? $payload['start'] ?? null,
            'note' => $payload['note'] ?? ($disposition !== '' ? $disposition : null),
            'raw' => $payload,
        ];
    }

    /**
     * Store one missed call, merging repeats of the same number inside
     * the dedupe window and ignoring an already-seen external id.
     * Returns ['call' => row, 'duplicate' => bool, 'merged' => bool].
     */
    public function ingest(array $data, string $source): array
    {
        $number = self::normalizeNumber(isset($data['caller_number']) ? (string) $data['caller_number'] : null);
        if ($number === null) {
            throw ValidationException::withMessages(['caller_number' => __('tamasyar::tamasyar.errors.invalid_number')]);
        }
        $calledAt = ! empty($data['called_at'])
            ? Carbon::parse((string) $data['called_at']) : now();
        $externalId = ! empty($data['external_id']) ? (string) $data['external_id'] : null;
        $name = ! empty($data['caller_name']) ? trim((string) $data['caller_name']) : null;

        return DB::transaction(function () use ($data, $source, $number, $calledAt, $externalId, $name) {
            if ($externalId !== null) {
                $seen = $this->rows('calls')->where('external_id', $externalId)->first();
                if ($seen !== null) {
                    return ['call' => $seen, 'duplicate' => true, 'merged' => false];
                }
            }
            $customer = $this->customers?->findByMobile($this->shop, $number);
            $windowStart = $calledAt->copy()->subHours($this->dedupeWindowHours());
            $open = $this->rows('calls')
                ->where('caller_number', $number)
                ->whereIn('status', self::OPEN_STATUSES)
                ->where('last_called_at', '>=', $windowStart)
                ->orderByDesc('last_called_at')->first();
            if ($open !== null) {
                $repeat = (int) $open->repeat_count + 1;
                $lastCalled = max($calledAt, Carbon::parse($open->last_called_at));
                [$due, $slaDue] = $this->dueTimes($calledAt);
                $this->rows('calls')->where('id', $open->id)->update([
                    'repeat_count' => $repeat,
                    'last_called_at' => $lastCalled,
                    'caller_name' => $open->caller_name ?? $name ?? ($customer['name'] ?? null),
                    'customer_id' => $open->customer_id ?? ($customer['id'] ?? null),
                    'priority' => $this->priority($repeat, ($customer['id'] ?? null) ?? $open->customer_id, $calledAt),
                    // A repeat makes it more urgent, never less.
                    'due_at' => min(Carbon::parse($open->due_at ?? $due), $due),
                    'sla_due_at' => min(Carbon::parse($open->sla_due_at ?? $slaDue), $slaDue),
                    'updated_at' => now(),
                ]);

                return ['call' => $this->call((int) $open->id), 'duplicate' => false, 'merged' => true];
            }
            [$due, $slaDue] = $this->dueTimes($calledAt);
            $id = $this->add('calls', [
                'external_id' => $externalId,
                'source' => in_array($source, self::SOURCES, true) ? $source : 'manual',
                'caller_number' => $number,
                'caller_name' => $name ?? ($customer['name'] ?? null),
                'customer_id' => $customer['id'] ?? null,
                'called_at' => $calledAt,
                'last_called_at' => $calledAt,
                'repeat_count' => 1,
                'status' => 'new',
                'priority' => $this->priority(1, $customer['id'] ?? null, $calledAt),
                'next_action' => __('tamasyar::tamasyar.next_actions.new'),
                'due_at' => $due,
                'sla_due_at' => $slaDue,
                'note' => ! empty($data['note']) ? (string) $data['note'] : null,
                'raw' => isset($data['raw']) ? json_encode($data['raw'], JSON_UNESCAPED_UNICODE) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['call' => $this->call($id), 'duplicate' => false, 'merged' => false];
        });
    }

    /** Repeat callers and known customers first, then the freshest. */
    public function priority(int $repeatCount, ?int $customerId, Carbon $calledAt): int
    {
        $score = ($repeatCount - 1) * 20;
        if ($customerId !== null) {
            $score += 30;
            if ($this->customers?->hasOrders($this->shop, $customerId)) {
                $score += 20;
            }
        }
        $ageMinutes = $calledAt->diffInMinutes(now(), false);
        $score += $ageMinutes <= 60 ? 10 : ($ageMinutes <= 1440 ? 5 : 0);

        return $score;
    }

    /**
     * Import a CSV export (Issabel CDR or a plain list). Header names are
     * matched in English and Persian; invalid rows are counted, not fatal.
     */
    public function importCsv(string $csv): array
    {
        $csv = ltrim($csv, "\xEF\xBB\xBF");
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $csv) ?: []),
            fn (string $line) => $line !== ''));
        $counts = ['imported' => 0, 'merged' => 0, 'duplicates' => 0, 'skipped' => 0];
        if ($lines === []) {
            return $counts;
        }
        $aliases = [
            'caller_number' => ['caller_number', 'number', 'phone', 'caller', 'mobile', 'src', 'شماره', 'موبایل', 'تماس‌گیرنده'],
            'caller_name' => ['caller_name', 'name', 'cnam', 'نام'],
            'called_at' => ['called_at', 'calldate', 'date', 'time', 'datetime', 'تاریخ', 'زمان'],
            'external_id' => ['external_id', 'uniqueid', 'id', 'شناسه'],
            'note' => ['note', 'disposition', 'توضیح'],
        ];
        $header = array_map(fn ($cell) => mb_strtolower(trim((string) $cell)), str_getcsv($lines[0]));
        $columns = [];
        foreach ($aliases as $field => $names) {
            foreach ($header as $index => $cell) {
                if (in_array($cell, $names, true)) {
                    $columns[$field] = $index;
                    break;
                }
            }
        }
        $hasHeader = isset($columns['caller_number']);
        if (! $hasHeader) {
            // Headerless: number[, name[, called_at]] per line.
            $columns = ['caller_number' => 0, 'caller_name' => 1, 'called_at' => 2];
        }
        foreach (array_slice($lines, $hasHeader ? 1 : 0, 1000) as $line) {
            $cells = str_getcsv($line);
            $row = [];
            foreach ($columns as $field => $index) {
                $row[$field] = isset($cells[$index]) ? trim((string) $cells[$index]) : null;
            }
            if (! empty($row['note']) && strtoupper($row['note']) === 'ANSWERED') {
                $counts['skipped']++;

                continue;
            }
            try {
                $result = $this->ingest($row, 'csv');
            } catch (\Throwable) {
                $counts['skipped']++;

                continue;
            }
            $counts[$result['duplicate'] ? 'duplicates' : ($result['merged'] ? 'merged' : 'imported')]++;
        }

        return $counts;
    }

    /** Local simulator: a fake missed call without a real PBX. */
    public function simulate(?string $number = null, ?string $name = null, ?Carbon $calledAt = null): array
    {
        return $this->ingest([
            'caller_number' => $number ?: '0912'.random_int(1000000, 9999999),
            'caller_name' => $name,
            'called_at' => $calledAt ?? now(),
            'external_id' => 'sim-'.Str::uuid(),
        ], 'simulator');
    }

    // ---- Queue, assignment, statuses, attempts ----

    public function call(int $id): object
    {
        return $this->rows('calls')->find($id) ?? abort(404);
    }

    /** Open queue first: highest priority, then earliest due. */
    public function queue(?string $status = null, ?int $assignee = null): Collection
    {
        $query = $this->rows('calls');
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $query->where('status', $status);
        } else {
            $query->whereIn('status', self::OPEN_STATUSES);
        }
        if ($assignee !== null) {
            $query->where('assignee_user_id', $assignee);
        }

        return $query->orderByDesc('priority')->orderBy('due_at')->orderByDesc('id')
            ->limit(100)->get()
            ->each(function (object $call) {
                $call->is_overdue = $call->due_at !== null && Carbon::parse($call->due_at)->isPast()
                    && in_array($call->status, self::OPEN_STATUSES, true);
                $call->sla_breached = $call->sla_due_at !== null && Carbon::parse($call->sla_due_at)->isPast()
                    && $call->first_response_at === null
                    && in_array($call->status, self::OPEN_STATUSES, true);
            });
    }

    public function assign(int $id, ?int $userId, ?int $actorId = null): object
    {
        $call = $this->call($id);
        if ($userId !== null) {
            if ($this->team !== null && ! $this->team->userExists($this->shop, $userId)) {
                abort(404);
            }
        }
        $this->rows('calls')->where('id', $id)->update([
            'assignee_user_id' => $userId,
            'status' => $call->status === 'new' && $userId !== null ? 'in_progress' : $call->status,
            'next_action' => $call->status === 'new' && $userId !== null
                ? __('tamasyar::tamasyar.next_actions.in_progress') : $call->next_action,
            'updated_at' => now(),
        ]);
        $this->log($id, 'assign', $userId === null ? 'unassigned' : 'assigned', null, $actorId);

        return $this->call($id);
    }

    public function setStatus(int $id, string $status, ?int $actorId = null, ?string $note = null): object
    {
        $this->check(in_array($status, self::STATUSES, true), __('tamasyar::tamasyar.errors.invalid_status'));
        $call = $this->call($id);
        $resolved = in_array($status, ['recovered', 'converted', 'closed'], true);
        $this->rows('calls')->where('id', $id)->update([
            'status' => $status,
            'next_action' => __('tamasyar::tamasyar.next_actions.'.$status),
            'first_response_at' => $call->first_response_at
                ?? (in_array($status, ['called', 'recovered', 'converted'], true) ? now() : null),
            'resolved_at' => $resolved ? now() : null,
            'note' => $note ?? $call->note,
            'updated_at' => now(),
        ]);
        $this->log($id, 'status', $status, $note, $actorId);

        return $this->call($id);
    }

    /** Record a follow-up attempt; a call attempt moves new → called. */
    public function logAttempt(int $id, string $kind, ?string $outcome, ?string $body, ?int $actorId = null): object
    {
        $this->check(in_array($kind, ['call', 'message', 'note'], true), __('tamasyar::tamasyar.errors.invalid_status'));
        $call = $this->call($id);
        $this->log($id, $kind, $outcome, $body, $actorId);
        if ($kind === 'call' && in_array($call->status, ['new', 'in_progress'], true)) {
            $this->rows('calls')->where('id', $id)->update([
                'status' => 'called',
                'next_action' => __('tamasyar::tamasyar.next_actions.called'),
                'first_response_at' => $call->first_response_at ?? now(),
                'updated_at' => now(),
            ]);
        }

        return $this->call($id);
    }

    public function attempts(int $id): Collection
    {
        $this->call($id);

        return $this->rows('follow_ups')->where('missed_call_id', $id)
            ->orderByDesc('id')->get();
    }

    private function log(int $callId, string $kind, ?string $outcome, ?string $body, ?int $actorId): void
    {
        $this->add('follow_ups', [
            'missed_call_id' => $callId,
            'user_id' => $actorId,
            'kind' => $kind,
            'outcome' => $outcome,
            'body' => $body,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---- Message templates (stored now, sent from phase 2) ----

    public function templates(): Collection
    {
        return $this->rows('templates')->orderBy('channel')->orderBy('name')->get();
    }

    public function saveTemplate(string $name, string $channel, string $body): int
    {
        $this->check(in_array($channel, self::TEMPLATE_CHANNELS, true), __('tamasyar::tamasyar.errors.invalid_status'));

        return $this->add('templates', [
            'name' => $name, 'channel' => $channel, 'body' => $body, 'active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function setTemplateActive(int $id, bool $active): void
    {
        $this->rows('templates')->find($id) ?? abort(404);
        $this->rows('templates')->where('id', $id)
            ->update(['active' => $active ? 1 : 0, 'updated_at' => now()]);
    }
}
