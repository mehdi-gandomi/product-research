<?php

namespace App\Modules\TamasYar;

use App\Modules\TamasYar\Contracts\CustomerDirectory;
use App\Modules\TamasYar\Contracts\Messenger;
use App\Modules\TamasYar\Contracts\OrderGateway;
use App\Modules\TamasYar\Contracts\TeamDirectory;
use App\Modules\TamasYar\Messengers\HttpMessenger;
use App\Modules\TamasYar\Messengers\MockMessenger;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tamas Yar (تماس‌یار): missed-call follow-up beside the order core.
 *
 * Phase 1 is intake + queue: a signed Issabel/Asterisk webhook
 * (CDR-shaped payloads are adapted here), CSV import, manual panel entry
 * and a local simulator all land in one deduped follow-up queue with
 * priority, an SLA deadline, a next action and a due time.
 *
 * Phase 3 completes the panel: unified filters (status, assignee,
 * source, search, overdue-only), the report (missed / recovered /
 * converted, recovery and conversion rates, average first-response
 * time, SLA-overdue count, per-status and per-source breakdowns) and
 * labeled sample data. The same report feeds the workspace tab and
 * the standalone Filament page.
 *
 * Phase 2 adds the follow-up itself: editable templates rendered with
 * {shop}/{number}/{name}/{link}, sending through the Messenger contract
 * (MockMessenger by default — real sending only when the shop saved its
 * own channel endpoint+key in the encrypted panel settings or .env),
 * auto-send rules (business hours only, a daily cap per number, stop
 * after a reply or recovery, one automatic message per call), callback
 * scheduling with panel reminders, and conversion to a host order
 * through the OrderGateway contract with a two-way link. Every send
 * attempt — mock, sent, failed or skipped — is logged.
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

    private ?Messenger $messenger;

    private ?OrderGateway $orders;

    public function __construct(public readonly int $shop, ?CustomerDirectory $customers = null, ?TeamDirectory $team = null, ?Messenger $messenger = null, ?OrderGateway $orders = null)
    {
        $this->customers = $customers ?? (app()->bound(CustomerDirectory::class) ? app(CustomerDirectory::class) : null);
        $this->team = $team ?? (app()->bound(TeamDirectory::class) ? app(TeamDirectory::class) : null);
        $this->messenger = $messenger ?? (app()->bound(Messenger::class) ? app(Messenger::class) : null);
        $this->orders = $orders ?? (app()->bound(OrderGateway::class) ? app(OrderGateway::class) : null);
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

        $result = DB::transaction(function () use ($data, $source, $number, $calledAt, $externalId, $name) {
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
        // A fresh PBX call gets its automatic message right away when
        // the shop turned auto-send on; the rules inside sendMessage
        // (hours, cap, stop, once per call) decide whether it goes out.
        // Outside the transaction: sending must never hold the intake.
        if ($source === 'webhook' && ! $result['duplicate'] && $this->enabled() && $this->autoSendEnabled()) {
            $this->sendMessage((int) $result['call']->id, auto: true);
            $result['call'] = $this->call((int) $result['call']->id);
        }

        return $result;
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

    /**
     * Open queue first: highest priority, then earliest due. Panel
     * filters (phase 3): status, assignee (0 = unassigned), source,
     * free-text search over number/name, and overdue-only.
     */
    public function queue(?string $status = null, ?int $assignee = null, ?string $source = null, ?string $search = null, bool $overdueOnly = false): Collection
    {
        $query = $this->rows('calls');
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $query->where('status', $status);
        } elseif ($status === 'all') {
            // Every status, still priority ordered.
        } else {
            $query->whereIn('status', self::OPEN_STATUSES);
        }
        if ($assignee !== null) {
            $assignee === 0
                ? $query->whereNull('assignee_user_id')
                : $query->where('assignee_user_id', $assignee);
        }
        if ($source !== null && in_array($source, self::SOURCES, true)) {
            $query->where('source', $source);
        }
        if ($search !== null && trim($search) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
            $digits = self::normalizeNumber($search);
            $query->where(function ($inner) use ($term, $digits) {
                $inner->whereLike('caller_name', $term)
                    ->orWhereLike('caller_number', $term);
                if ($digits !== null) {
                    $inner->orWhere('caller_number', $digits);
                }
            });
        }
        if ($overdueOnly) {
            $query->whereIn('status', self::OPEN_STATUSES)
                ->where(fn ($inner) => $inner->where('due_at', '<', now())
                    ->orWhere(fn ($sla) => $sla->whereNull('first_response_at')
                        ->where('sla_due_at', '<', now())));
        }

        return $query->orderByDesc('priority')->orderBy('due_at')->orderByDesc('id')
            ->limit(100)->get()
            ->each(function (object $call) {
                $call->is_overdue = $call->due_at !== null && Carbon::parse($call->due_at)->isPast()
                    && in_array($call->status, self::OPEN_STATUSES, true);
                $call->sla_breached = $call->sla_due_at !== null && Carbon::parse($call->sla_due_at)->isPast()
                    && $call->first_response_at === null
                    && in_array($call->status, self::OPEN_STATUSES, true);
                $call->is_sample = is_string($call->external_id)
                    && str_starts_with($call->external_id, 'sample-');
            });
    }

    // ---- Report (phase 3) ----

    /**
     * Missed / recovered / converted counts, recovery and conversion
     * rates, average first-response minutes and the SLA-overdue count
     * for a period (by called_at; null bounds mean all time). The
     * SLA-overdue count is always "right now": open, never responded,
     * past the SLA deadline. Recovered includes converted, since a
     * converted call was recovered first.
     */
    public function report(?Carbon $from = null, ?Carbon $to = null): array
    {
        $period = fn () => $this->rows('calls')
            ->when($from !== null, fn ($query) => $query->where('called_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->where('called_at', '<=', $to));

        $missed = $period()->count();
        $converted = $period()->where('status', 'converted')->count();
        $recovered = $period()->whereIn('status', ['recovered', 'converted'])->count();
        $open = $period()->whereIn('status', self::OPEN_STATUSES)->count();

        $responseMinutes = $period()->whereNotNull('first_response_at')
            ->get(['called_at', 'first_response_at'])
            ->map(fn (object $call) => Carbon::parse($call->called_at)
                ->diffInMinutes(Carbon::parse($call->first_response_at), false))
            ->filter(fn ($minutes) => $minutes >= 0);
        $avgResponse = $responseMinutes->isEmpty()
            ? null : (int) round($responseMinutes->avg());

        $slaOverdue = $this->rows('calls')->whereIn('status', self::OPEN_STATUSES)
            ->whereNull('first_response_at')->where('sla_due_at', '<', now())->count();
        $dueOverdue = $this->rows('calls')->whereIn('status', self::OPEN_STATUSES)
            ->where('due_at', '<', now())->count();

        $byStatus = array_fill_keys(self::STATUSES, 0);
        foreach ($period()->selectRaw('status, count(*) as total')->groupBy('status')->get() as $row) {
            $byStatus[$row->status] = (int) $row->total;
        }
        $bySource = array_fill_keys(self::SOURCES, 0);
        foreach ($period()->selectRaw('source, count(*) as total')->groupBy('source')->get() as $row) {
            if (isset($bySource[$row->source])) {
                $bySource[$row->source] = (int) $row->total;
            }
        }
        $messages = array_fill_keys(['mock', 'sent', 'failed', 'skipped'], 0);
        if (Schema::hasTable('tamasyar_messages')) {
            $messageRows = $this->rows('messages')
                ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from))
                ->when($to !== null, fn ($query) => $query->where('created_at', '<=', $to))
                ->selectRaw('status, count(*) as total')->groupBy('status')->get();
            foreach ($messageRows as $row) {
                if (isset($messages[$row->status])) {
                    $messages[$row->status] = (int) $row->total;
                }
            }
        }

        return [
            'missed' => $missed,
            'recovered' => $recovered,
            'converted' => $converted,
            'open' => $open,
            'recovery_rate' => $missed > 0 ? (int) round($recovered * 100 / $missed) : 0,
            'conversion_rate' => $missed > 0 ? (int) round($converted * 100 / $missed) : 0,
            'avg_response_minutes' => $avgResponse,
            'responded' => $responseMinutes->count(),
            'sla_overdue' => $slaOverdue,
            'due_overdue' => $dueOverdue,
            'by_status' => $byStatus,
            'by_source' => $bySource,
            'messages' => $messages,
        ];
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

    // ---- Message templates ----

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

    public function updateTemplate(int $id, string $name, string $channel, string $body): void
    {
        $this->check(in_array($channel, self::TEMPLATE_CHANNELS, true), __('tamasyar::tamasyar.errors.invalid_status'));
        $this->rows('templates')->find($id) ?? abort(404);
        $this->rows('templates')->where('id', $id)->update([
            'name' => $name, 'channel' => $channel, 'body' => $body, 'updated_at' => now(),
        ]);
    }

    /** First active template for a channel (the auto-send default). */
    public function defaultTemplate(string $channel): ?object
    {
        return $this->rows('templates')->where('channel', $channel)
            ->where('active', 1)->orderBy('id')->first();
    }

    // ---- Messaging settings: identity, auto-send rules, channel keys ----

    public function businessName(): string
    {
        return $this->setting('tamasyar.business_name') ?? '';
    }

    public function shopLink(): string
    {
        return $this->setting('tamasyar.link') ?? '';
    }

    /** Auto-send is opt-in on top of the module toggle; default off. */
    public function autoSendEnabled(): bool
    {
        return $this->setting('tamasyar.auto_send') === '1';
    }

    public function autoChannel(): string
    {
        $channel = $this->setting('tamasyar.auto_channel');

        return in_array($channel, self::TEMPLATE_CHANNELS, true) ? $channel : 'sms';
    }

    /** Successful/mock messages per number per day; auto-send cap. */
    public function dailyCap(): int
    {
        return max(1, (int) ($this->setting('tamasyar.daily_cap') ?? 2));
    }

    public function saveMessagingPolicy(string $businessName, string $link, bool $autoSend, string $autoChannel, int $dailyCap): void
    {
        $this->check(in_array($autoChannel, self::TEMPLATE_CHANNELS, true), __('tamasyar::tamasyar.errors.invalid_status'));
        $this->putSetting('tamasyar.business_name', trim($businessName));
        $this->putSetting('tamasyar.link', trim($link));
        $this->putSetting('tamasyar.auto_send', $autoSend ? '1' : '0');
        $this->putSetting('tamasyar.auto_channel', $autoChannel);
        $this->putSetting('tamasyar.daily_cap', (string) max(1, $dailyCap));
    }

    /**
     * Channel endpoints/keys: encrypted panel setting wins, .env
     * (config/tamasyar.php) is the self-hosted fallback. Keys are
     * sms_url/sms_key/sms_sender, whatsapp_*, telegram_*, bale_*.
     *
     * @return array<string, ?string>
     */
    public function messengerSettings(): array
    {
        $settings = [];
        foreach (self::TEMPLATE_CHANNELS as $channel) {
            foreach (['url', 'key', 'sender'] as $part) {
                $settings[$channel.'_'.$part] = config('tamasyar.messenger.'.$channel.'_'.$part);
            }
        }
        $cipher = $this->setting('tamasyar.messenger');
        if ($cipher !== null) {
            try {
                $saved = json_decode(Crypt::decryptString($cipher), true) ?: [];
                foreach ($settings as $key => $value) {
                    if (! empty($saved[$key])) {
                        $settings[$key] = (string) $saved[$key];
                    }
                }
            } catch (DecryptException) {
                // Unreadable panel keys fall back to env/mock, never crash.
            }
        }

        return $settings;
    }

    /** Merge non-empty values into the encrypted panel setting. */
    public function saveMessengerSettings(array $values, bool $clear = false): void
    {
        if ($clear) {
            $this->rows('settings')->where('key', 'tamasyar.messenger')->delete();

            return;
        }
        $saved = [];
        $cipher = $this->setting('tamasyar.messenger');
        if ($cipher !== null) {
            try {
                $saved = json_decode(Crypt::decryptString($cipher), true) ?: [];
            } catch (DecryptException) {
                $saved = [];
            }
        }
        foreach (self::TEMPLATE_CHANNELS as $channel) {
            foreach (['url', 'key', 'sender'] as $part) {
                $key = $channel.'_'.$part;
                if (isset($values[$key]) && trim((string) $values[$key]) !== '') {
                    $saved[$key] = trim((string) $values[$key]);
                }
            }
        }
        $this->putSetting('tamasyar.messenger', Crypt::encryptString(
            json_encode($saved, JSON_THROW_ON_ERROR)
        ));
    }

    /** Real sending needs both an endpoint and a key for the channel. */
    public function channelConfigured(string $channel): bool
    {
        $settings = $this->messengerSettings();

        return ! empty($settings[$channel.'_url']) && ! empty($settings[$channel.'_key']);
    }

    // ---- Sending ----

    /** Render {shop} {number} {name} {link} for one call. */
    public function renderTemplate(string $body, object $call): string
    {
        return strtr($body, [
            '{shop}' => $this->businessName(),
            '{number}' => (string) $call->caller_number,
            '{name}' => (string) ($call->caller_name ?? ''),
            '{link}' => $this->shopLink(),
        ]);
    }

    private function messengerFor(string $channel): Messenger
    {
        if ($this->messenger !== null) {
            return $this->messenger;
        }

        return $this->channelConfigured($channel)
            ? new HttpMessenger($this->messengerSettings())
            : new MockMessenger;
    }

    public function sentToday(string $number): int
    {
        return $this->rows('messages')->where('number', $number)
            ->whereIn('status', ['mock', 'sent'])
            ->where('created_at', '>=', now()->startOfDay())->count();
    }

    /**
     * Send (or log why not) one follow-up message. Rules: a reply,
     * recovery, conversion or closure stops every send; automatic
     * sends additionally run only in business hours, under the daily
     * cap for the number, and at most once per call. Without channel
     * keys the messenger is the mock and the log says so. Returns the
     * logged row: status mock|sent|failed|skipped, detail = reason.
     */
    public function sendMessage(int $id, ?int $templateId = null, ?string $channel = null, ?int $actorId = null, bool $auto = false): object
    {
        $call = $this->call($id);
        $template = $templateId !== null
            ? $this->rows('templates')->find($templateId)
            : $this->defaultTemplate($channel ?? $this->autoChannel());
        $channel = $template->channel ?? $channel ?? $this->autoChannel();
        $body = $template !== null ? $this->renderTemplate($template->body, $call) : null;

        $skip = null;
        if (! $this->enabled()) {
            $skip = 'module_off';
        } elseif ($call->replied_at !== null || in_array($call->status, ['recovered', 'converted', 'closed'], true)) {
            $skip = 'stopped';
        } elseif ($template === null) {
            $skip = 'no_template';
        } elseif ($auto && ! $this->inBusinessHours(now())) {
            $skip = 'outside_business_hours';
        } elseif ($auto && $this->sentToday((string) $call->caller_number) >= $this->dailyCap()) {
            $skip = 'daily_cap';
        } elseif ($auto && $this->rows('messages')->where('missed_call_id', $id)
            ->where('auto', 1)->whereIn('status', ['mock', 'sent'])->exists()) {
            $skip = 'already_sent';
        }

        if ($skip !== null) {
            $status = 'skipped';
            $detail = $skip;
        } else {
            $messenger = $this->messengerFor($channel);
            $result = $messenger->send($this->shop, $channel, (string) $call->caller_number, (string) $body);
            $status = $result['ok'] ? ($messenger instanceof MockMessenger ? 'mock' : 'sent') : 'failed';
            $detail = $result['detail'] ?? null;
        }

        $messageId = $this->add('messages', [
            'missed_call_id' => $id,
            'template_id' => $template->id ?? null,
            'channel' => $channel,
            'number' => $call->caller_number,
            'body' => $body,
            'status' => $status,
            'detail' => $detail,
            'auto' => $auto ? 1 : 0,
            'user_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->log($id, 'message', $status.($detail !== null ? ':'.$detail : ''), $body, $actorId);
        if (in_array($status, ['mock', 'sent'], true)) {
            $this->rows('calls')->where('id', $id)->update([
                'first_response_at' => $call->first_response_at ?? now(),
                'status' => $call->status === 'new' ? 'in_progress' : $call->status,
                'next_action' => $call->status === 'new'
                    ? __('tamasyar::tamasyar.next_actions.in_progress') : $call->next_action,
                'updated_at' => now(),
            ]);
        }

        return $this->rows('messages')->find($messageId);
    }

    /**
     * Scheduled sweep: one automatic message for every open call that
     * never got one. Returns per-status counts; all zero while the
     * module or auto-send is off.
     */
    public function autoSendDue(): array
    {
        $counts = ['mock' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
        if (! $this->enabled() || ! $this->autoSendEnabled()) {
            return $counts;
        }
        $calls = $this->rows('calls')->whereIn('status', self::OPEN_STATUSES)
            ->whereNull('replied_at')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('tamasyar_messages')
                ->whereColumn('tamasyar_messages.missed_call_id', 'tamasyar_calls.id')
                ->where('tamasyar_messages.auto', 1)
                ->whereIn('tamasyar_messages.status', ['mock', 'sent']))
            ->orderByDesc('priority')->orderBy('due_at')->limit(100)->get();
        foreach ($calls as $call) {
            $counts[$this->sendMessage((int) $call->id, auto: true)->status]++;
        }

        return $counts;
    }

    public function messages(int $id): Collection
    {
        $this->call($id);

        return $this->rows('messages')->where('missed_call_id', $id)
            ->orderByDesc('id')->get();
    }

    /** The customer answered: automatic (and manual) sending stops. */
    public function markReplied(int $id, ?int $actorId = null, ?string $note = null): object
    {
        $call = $this->call($id);
        $this->rows('calls')->where('id', $id)->update([
            'replied_at' => $call->replied_at ?? now(),
            'status' => $call->status === 'new' ? 'in_progress' : $call->status,
            'updated_at' => now(),
        ]);
        $this->log($id, 'reply', 'replied', $note, $actorId);

        return $this->call($id);
    }

    // ---- Callback scheduling ----

    public function scheduleCallback(int $id, ?Carbon $at, ?int $actorId = null, ?string $note = null): object
    {
        $call = $this->call($id);
        $this->rows('calls')->where('id', $id)->update([
            'callback_at' => $at,
            'due_at' => $at ?? $call->due_at,
            'status' => $at !== null && $call->status === 'new' ? 'in_progress' : $call->status,
            'next_action' => $at !== null
                ? __('tamasyar::tamasyar.next_actions.callback') : $call->next_action,
            'updated_at' => now(),
        ]);
        $this->log($id, 'callback', $at?->format('Y-m-d H:i'), $note, $actorId);

        return $this->call($id);
    }

    /** Panel reminder list: callbacks whose time has come, still open. */
    public function dueCallbacks(): Collection
    {
        return $this->rows('calls')->whereIn('status', self::OPEN_STATUSES)
            ->whereNotNull('callback_at')->where('callback_at', '<=', now())
            ->orderBy('callback_at')->limit(50)->get();
    }

    public function upcomingCallbacks(): Collection
    {
        return $this->rows('calls')->whereIn('status', self::OPEN_STATUSES)
            ->whereNotNull('callback_at')->orderBy('callback_at')->limit(50)->get();
    }

    // ---- Conversion to a host order ----

    /**
     * Convert a recovered call through the OrderGateway contract.
     * Idempotent: a call that already has an order returns it. The
     * module stores order_id; the host adapter links back from the
     * order (external_id/source note), so the link is two-way.
     */
    public function convertToOrder(int $id, array $input, ?int $actorId = null): object
    {
        $call = $this->call($id);
        if ($call->order_id !== null) {
            return $call;
        }
        $this->check($this->orders !== null, __('tamasyar::tamasyar.errors.no_order_gateway'));
        $this->check(! empty($input['amount']) && (int) $input['amount'] > 0,
            __('tamasyar::tamasyar.errors.order_amount'));
        $orderId = $this->orders->createOrderFromCall($this->shop, $call, $input);
        $this->rows('calls')->where('id', $id)->update([
            'order_id' => $orderId,
            'status' => 'converted',
            'next_action' => __('tamasyar::tamasyar.next_actions.converted'),
            'first_response_at' => $call->first_response_at ?? now(),
            'resolved_at' => now(),
            'updated_at' => now(),
        ]);
        $this->log($id, 'convert', (string) $orderId, $input['note'] ?? null, $actorId);

        return $this->call($id);
    }
}
