<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\XlsxWriter;
use Illuminate\Http\Request;

/** تصدير أي تقرير إلى ملف Excel بالفلاتر نفسها المعروضة */
class ReportExportController extends Controller
{
    public function show(Request $request, string $report)
    {
        abort_unless($request->user()?->can('reports.view'), 403);

        $class = ReportPrintController::REPORTS[$report] ?? null;

        abort_unless($class, 404);

        $data = $class::printData($request->only([
            'from', 'until', 'user_id', 'payment_method', 'customer_id', 'type',
            'warehouse_id', 'order', 'limit',
        ]));

        $r = $data['report'];
        $x = new XlsxWriter();

        // ورقة الملخص
        $summary = $x->sheet('الملخص');
        $summary->row([$data['title']], 'bold');

        if ($store = Setting::get('store_name')) {
            $summary->row([$store]);
        }

        $summary->row(['الفترة', ($data['filters']['from'] ?? '') . ' إلى ' . ($data['filters']['until'] ?? '')]);
        $summary->row(['تاريخ التصدير', now()->format('Y-m-d H:i')]);

        if (! empty($r['note'])) {
            $summary->row([$r['note']]);
        }

        if (! empty($r['stats'])) {
            $summary->row([]);
            $summary->row(['البند', 'القيمة'], 'header');

            foreach ($r['stats'] as $s) {
                $summary->row([$s['label'], $s['value']]);
            }
        }

        // ورقة لكل جدول
        foreach ($r['tables'] ?? [] as $t) {
            $sheet = $x->sheet($t['title']);
            $sheet->row($t['headers'], 'header');

            foreach ($t['rows'] as $row) {
                $sheet->row($row);
            }

            if (! empty($t['footer'])) {
                $sheet->row($t['footer'], 'bold');
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $x->save($tmp);

        $name = preg_replace('/[^\p{L}\p{N}_-]+/u', '-', $data['title'])
            . '-' . ($data['filters']['from'] ?? '') . '_' . ($data['filters']['until'] ?? '') . '.xlsx';

        return response()->download($tmp, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
