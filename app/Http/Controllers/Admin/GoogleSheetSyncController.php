<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exports\SheetExport;
use App\Services\SheetData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Maatwebsite\Excel\Facades\Excel;

class GoogleSheetSyncController extends Controller
{
    public function index()
    {
        return view('admin.google-sheet-sync.index');
    }

    public function sync(Request $request)
    {
        $request->validate([
            'type' => 'required|in:work-orders,finance,attendance',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        try {
            $params = [];
            if ($request->filled('start_date')) {
                $params['--start'] = $request->start_date;
            }
            if ($request->filled('end_date')) {
                $params['--end'] = $request->end_date;
            }

            $command = match($request->type) {
                'finance' => 'sync:finance-sheet',
                'attendance' => 'sync:attendance-sheet',
                default => 'sync:work-orders-sheet',
            };
            
            Artisan::call($command, $params);
            $output = Artisan::output();

            $typeLabel = match($request->type) {
                'finance' => 'Keuangan',
                'attendance' => 'Presensi',
                default => 'Work Order',
            };
            
            return redirect()
                ->route('admin.google-sheet-sync.index')
                ->with('success', "Data $typeLabel berhasil disync ke Google Spreadsheet. " . trim($output));
        } catch (\Exception $e) {
            return redirect()
                ->route('admin.google-sheet-sync.index')
                ->with('error', 'Gagal sync: ' . $e->getMessage());
        }
    }

    public function export(Request $request)
    {
        $request->validate([
            'type' => 'required|in:work-orders,finance,attendance',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);

        $data = match($request->type) {
            'finance' => SheetData::finance($request->start_date, $request->end_date),
            'attendance' => SheetData::attendance($request->start_date, $request->end_date),
            default => SheetData::workOrders($request->start_date, $request->end_date),
        };

        $typeLabel = match($request->type) {
            'finance' => 'keuangan',
            'attendance' => 'presensi',
            default => 'work-orders',
        };

        $fileName = $typeLabel . '-' . now()->format('Ymd-His') . '.xlsx';

        return Excel::download(new SheetExport($data['headers'], $data['rows']), $fileName);
    }
}
