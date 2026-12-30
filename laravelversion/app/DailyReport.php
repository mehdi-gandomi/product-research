<?php

namespace App;

use App\Models\Order;
use Illuminate\Support\Carbon;

/** Daily seller report: today's orders, open balances and overdue follow-ups. */
final class DailyReport
{
    public function __construct(public readonly int $shop) {}

    public function summary(?Carbon $day = null): array
    {
        $day ??= today();
        $store = new Store($this->shop);
        $todayOrders = Order::ledger($this->shop)
            ->whereDate('orders.created_at', $day)
            ->whereNotIn('stage', ['cancelled', 'returned'])
            ->orderBy('id')->get();
        $outstanding = Order::ledger($this->shop)
            ->whereNotIn('stage', ['cancelled', 'returned'])
            ->get()->filter(fn ($order) => $order->balance > 0);

        return [
            'date' => $day->toDateString(),
            'today_orders' => $todayOrders,
            'today_count' => $todayOrders->count(),
            'today_sales' => (int) $todayOrders->sum('amount'),
            'today_payments' => (int) $store->rows('payments')
                ->where('status', 'approved')->whereDate('created_at', $day)->sum('amount'),
            'outstanding_total' => (int) $outstanding->sum('balance'),
            'outstanding_count' => $outstanding->count(),
            'overdue' => Order::overdue($this->shop)->get(),
            'pending_receipts' => $store->rows('payments')->where('status', 'pending_review')->count(),
        ];
    }

    /** Rows for CSV/Excel export: summary metrics, today's orders, overdue follow-ups. */
    public function exportRows(?Carbon $day = null): array
    {
        $summary = $this->summary($day);
        $rows = [
            [__('shop.daily.section'), __('shop.daily.metric'), __('shop.daily.value')],
            [__('shop.daily.summary'), __('shop.daily.today_orders'), $summary['today_count']],
            [__('shop.daily.summary'), __('shop.daily.today_sales'), $summary['today_sales']],
            [__('shop.daily.summary'), __('shop.daily.today_payments'), $summary['today_payments']],
            [__('shop.daily.summary'), __('shop.daily.outstanding'), $summary['outstanding_total']],
            [__('shop.daily.summary'), __('shop.daily.outstanding_count'), $summary['outstanding_count']],
            [__('shop.daily.summary'), __('shop.daily.overdue'), $summary['overdue']->count()],
            [__('shop.daily.summary'), __('shop.daily.pending_receipts'), $summary['pending_receipts']],
            [],
            [__('shop.daily.orders_today')],
            __('shop.daily.headers'),
        ];
        foreach ($summary['today_orders'] as $order) {
            $rows[] = $this->orderRow($order);
        }
        $rows[] = [];
        $rows[] = [__('shop.daily.overdue_section')];
        $rows[] = __('shop.daily.headers');
        foreach ($summary['overdue'] as $order) {
            $rows[] = $this->orderRow($order);
        }

        return $rows;
    }

    private function orderRow(object $order): array
    {
        return [
            $order->id, $order->title, $order->channel_kind, $order->amount, $order->shipping_fee,
            $order->balance, Order::stageLabel($order->stage), $order->next_action, $order->due_at, $order->created_at,
        ];
    }

    /** Minimal XLSX writer (inline strings) so Excel export needs no extra package. */
    public static function xlsx(array $rows): string
    {
        $sheetRows = '';
        foreach (array_values($rows) as $index => $row) {
            $cells = '';
            foreach (array_values($row) as $column => $value) {
                $ref = self::columnName($column).($index + 1);
                if (is_int($value) || is_float($value)) {
                    $cells .= '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                } elseif ($value !== null && $value !== '') {
                    $cells .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'
                        .htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
                }
            }
            $sheetRows .= '<row r="'.($index + 1).'">'.$cells.'</row>';
        }
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .$sheetRows.'</sheetData></worksheet>';
        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Daily" sheetId="1" r:id="rId1"/></sheets></workbook>';
        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';
        $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>';

        $path = tempnam(sys_get_temp_dir(), 'daily-report-');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', $types);
        $zip->addFromString('_rels/.rels', $rels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
        $binary = (string) file_get_contents($path);
        unlink($path);

        return $binary;
    }

    private static function columnName(int $index): string
    {
        $name = '';
        do {
            $name = chr(65 + $index % 26).$name;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);

        return $name;
    }
}
