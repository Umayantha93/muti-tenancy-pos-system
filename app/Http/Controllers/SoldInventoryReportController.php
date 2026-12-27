<?php

namespace App\Http\Controllers;

use App\Models\BillItem;
use App\Models\BillRefundItem;
use App\Support\BranchQuery;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SoldInventoryReportController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        return response()->json($this->report($request, $data['from'], $data['to'], $data['type'] === 'full'));
    }

    public function export(Request $request): Response|StreamedResponse
    {
        $data = $this->validated($request, true);
        $full = $data['type'] === 'full';
        $report = $this->report($request, $data['from'], $data['to'], $full);
        $filename = sprintf('sold-inventory-%s-to-%s-%s.%s', $data['from'], $data['to'], $data['type'], $data['format']);

        return $data['format'] === 'xlsx'
            ? $this->excel($report, $filename)
            : $this->pdf($report, $filename);
    }

    /**
     * @return array{from: string, to: string, type: string, format?: string}
     */
    private function validated(Request $request, bool $download = false): array
    {
        $rules = [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'type' => ['nullable', 'in:normal,full'],
        ];
        if ($download) {
            $rules['format'] = ['required', 'in:xlsx,pdf'];
        }
        $data = $request->validate($rules);
        $from = Carbon::parse($data['from'] ?? now()->startOfMonth())->toDateString();
        $to = Carbon::parse($data['to'] ?? now()->endOfMonth())->toDateString();
        if ($from > $to) {
            abort(422, 'The date range is backwards.');
        }

        return [
            'from' => $from,
            'to' => $to,
            'type' => $data['type'] ?? 'normal',
            'format' => $data['format'] ?? null,
        ];
    }

    /**
     * @return array{
     *   from: string,
     *   to: string,
     *   detail: string,
     *   most_sold: list<array{name: string, sold_qty: float, income: float}>,
     *   rows: list<array<string, mixed>>,
     *   sold_qty: float,
     *   income: float
     * }
     */
    private function report(Request $request, string $from, string $to, bool $full): array
    {
        $items = BillItem::query()
            ->with([
                'bill:id,admission_date,is_free,is_comeback,branch_id',
                'part:id,name',
            ])
            ->whereIn('type', ['part', 'product'])
            ->where('shop_use', false)
            ->whereHas('bill', function ($query) use ($from, $to) {
                BranchQuery::constrain($query)
                    ->whereDate('admission_date', '>=', $from)
                    ->whereDate('admission_date', '<=', $to)
                    ->where('is_comeback', false);
            })
            ->get();

        $refunds = $items->isEmpty()
            ? collect()
            : BillRefundItem::query()
                ->whereIn('bill_item_id', $items->pluck('id'))
                ->selectRaw('bill_item_id, SUM(quantity) as qty, SUM(amount) as amount')
                ->groupBy('bill_item_id')
                ->get()
                ->keyBy('bill_item_id');

        $daily = [];
        foreach ($items as $item) {
            $refund = $refunds->get($item->id);
            $qty = round(max(0, (float) $item->quantity - (float) ($refund->qty ?? 0)), 2);
            $income = ($item->bill?->is_free || $item->is_free)
                ? 0.0
                : round(max(0, (float) $item->line_total - (float) ($refund->amount ?? 0)), 2);
            if ($qty <= 0 && $income <= 0) {
                continue;
            }
            $name = trim((string) $item->description);
            if ($name === '') {
                $name = $item->part?->name ?: 'Item';
            }
            $date = $item->bill?->admission_date?->toDateString() ?? $from;
            $key = $date.'|'.mb_strtolower($name);
            $daily[$key] ??= ['date' => $date, 'name' => $name, 'sold_qty' => 0.0, 'income' => 0.0];
            $daily[$key]['sold_qty'] = round($daily[$key]['sold_qty'] + $qty, 2);
            $daily[$key]['income'] = round($daily[$key]['income'] + $income, 2);
        }

        $dailyRows = array_values($daily);
        usort($dailyRows, fn (array $a, array $b) => [$a['date'], mb_strtolower($a['name'])] <=> [$b['date'], mb_strtolower($b['name'])]);

        $summary = [];
        foreach ($dailyRows as $row) {
            $key = mb_strtolower($row['name']);
            $summary[$key] ??= ['name' => $row['name'], 'sold_qty' => 0.0, 'income' => 0.0];
            $summary[$key]['sold_qty'] = round($summary[$key]['sold_qty'] + $row['sold_qty'], 2);
            $summary[$key]['income'] = round($summary[$key]['income'] + $row['income'], 2);
        }
        $summaryRows = array_values($summary);
        usort($summaryRows, fn (array $a, array $b) => [$b['sold_qty'], mb_strtolower($a['name'])] <=> [$a['sold_qty'], mb_strtolower($b['name'])]);

        $mostSold = array_values(array_filter(
            array_slice($summaryRows, 0, 5),
            fn (array $row) => $row['sold_qty'] > 0,
        ));
        $rows = $full ? $dailyRows : $summaryRows;

        return [
            'from' => $from,
            'to' => $to,
            'detail' => $full ? 'full' : 'normal',
            'business' => $request->user()->tenant?->business_name ?? 'Business',
            'most_sold' => $mostSold,
            'rows' => $rows,
            'sold_qty' => round(array_sum(array_column($summaryRows, 'sold_qty')), 2),
            'income' => round(array_sum(array_column($summaryRows, 'income')), 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function excel(array $report, string $filename): StreamedResponse
    {
        $full = $report['detail'] === 'full';
        $headers = $full
            ? ['Date', 'Item name', 'Sold count', 'Total income']
            : ['Item name', 'Sold count', 'Total income'];
        $last = $full ? 'D' : 'C';

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sold inventory');
        $sheet->setCellValue('A1', $report['business']);
        $sheet->setCellValue('A2', ($full ? 'Full sold inventory' : 'Sold inventory').' · '.$report['from'].' to '.$report['to']);
        $sheet->getStyle('A1:A2')->getFont()->setBold(true);
        $sheet->getStyle('A1')->getFont()->setSize(14);

        $row = 4;
        $sheet->setCellValue("A{$row}", 'Most sold');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;
        $sheet->fromArray(['Item name', 'Sold count', 'Total income'], null, "A{$row}");
        $this->styleHeader($sheet, "A{$row}:C{$row}");
        if ($report['most_sold'] === []) {
            $row++;
            $sheet->setCellValue("A{$row}", 'No items sold in this range.');
        }
        foreach ($report['most_sold'] as $item) {
            $row++;
            $sheet->fromArray([$item['name'], $item['sold_qty'], $item['income']], null, "A{$row}");
            $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
        }

        $row += 2;
        $sheet->setCellValue("A{$row}", $full ? 'Full report' : 'Normal report');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;
        $sheet->fromArray($headers, null, "A{$row}");
        $this->styleHeader($sheet, "A{$row}:{$last}{$row}");
        foreach ($report['rows'] as $line) {
            $row++;
            $values = $full
                ? [$line['date'], $line['name'], $line['sold_qty'], $line['income']]
                : [$line['name'], $line['sold_qty'], $line['income']];
            $sheet->fromArray($values, null, "A{$row}");
            $sheet->getStyle($last.$row)->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $row++;
        $totalLabelColumn = $full ? 'B' : 'A';
        $qtyColumn = $full ? 'C' : 'B';
        $incomeColumn = $full ? 'D' : 'C';
        $sheet->setCellValue("{$totalLabelColumn}{$row}", 'Total');
        $sheet->setCellValue("{$qtyColumn}{$row}", $report['sold_qty']);
        $sheet->setCellValue("{$incomeColumn}{$row}", $report['income']);
        $sheet->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("{$incomeColumn}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        foreach (range('A', $last) as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function pdf(array $report, string $filename): Response
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($report), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function html(array $report): string
    {
        $e = fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $money = fn ($value): string => number_format((float) $value, 2);
        $qty = function ($value): string {
            $number = (float) $value;

            return abs($number - round($number)) < 0.001 ? (string) (int) round($number) : number_format($number, 2);
        };
        $full = $report['detail'] === 'full';
        $title = $full ? 'Full sold inventory' : 'Sold inventory';

        $html = '<html><head><meta charset="utf-8"><style>
            body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; color: #20221f; }
            h1 { font-size: 16px; margin: 0; }
            h2 { font-size: 13px; margin: 16px 0 6px; }
            p.sub { margin: 4px 0 12px; color: #4f544e; }
            table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
            th, td { border: 1px solid #d7d3c8; padding: 5px 6px; }
            th { background: #167c73; color: #fff; text-align: left; font-size: 9px; text-transform: uppercase; }
            td.num, th.num { text-align: right; white-space: nowrap; }
            tr.total td { font-weight: bold; background: #f3f0e8; }
        </style></head><body>';
        $html .= '<h1>'.$e($report['business']).'</h1>';
        $html .= '<p class="sub">'.$e($title).' · '.$e($report['from']).' to '.$e($report['to']).'</p>';
        $html .= '<h2>Most sold</h2>';
        $html .= '<table><thead><tr><th>Item name</th><th class="num">Sold count</th><th class="num">Total income</th></tr></thead><tbody>';
        if ($report['most_sold'] === []) {
            $html .= '<tr><td colspan="3">No items sold in this range.</td></tr>';
        }
        foreach ($report['most_sold'] as $item) {
            $html .= '<tr><td>'.$e($item['name']).'</td><td class="num">'.$qty($item['sold_qty']).'</td><td class="num">'.$money($item['income']).'</td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<h2>'.($full ? 'Full report' : 'Normal report').'</h2>';
        $html .= '<table><thead><tr>';
        if ($full) {
            $html .= '<th>Date</th>';
        }
        $html .= '<th>Item name</th><th class="num">Sold count</th><th class="num">Total income</th></tr></thead><tbody>';
        if ($report['rows'] === []) {
            $html .= '<tr><td colspan="'.($full ? 4 : 3).'">No items sold in this range.</td></tr>';
        }
        foreach ($report['rows'] as $line) {
            $html .= '<tr>';
            if ($full) {
                $html .= '<td>'.$e($line['date']).'</td>';
            }
            $html .= '<td>'.$e($line['name']).'</td><td class="num">'.$qty($line['sold_qty']).'</td><td class="num">'.$money($line['income']).'</td></tr>';
        }
        $html .= '<tr class="total"><td'.($full ? ' colspan="2"' : '').'>Total</td><td class="num">'.$qty($report['sold_qty']).'</td><td class="num">'.$money($report['income']).'</td></tr>';
        $html .= '</tbody></table></body></html>';

        return $html;
    }

    private function styleHeader(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('167C73');
    }
}
