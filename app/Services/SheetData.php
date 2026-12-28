<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\FinancialTransaction;
use App\Models\WorkOrder;

/**
 * Builder data untuk sync Google Sheet dan export Excel.
 * Satu sumber data — hasil sync gsheet dan download Excel selalu identik.
 */
class SheetData
{
    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, mixed>}
     */
    public static function workOrders(?string $startDate, ?string $endDate): array
    {
        $headers = [
            'No WO',
            'Tanggal Dibuat',
            'Tanggal Jadwal',
            'Jam Jadwal',
            'Urutan Job',
            'Tipe',
            'Kategori Jasa',
            'Status',
            'Customer',
            'Tipe Customer',
            'Company',
            'Phone Customer',
            'Lokasi',
            'Judul',
            'Deskripsi',
            'Vendor',
            'Teknisi',
            'Status Assignment',
            'Estimasi Biaya',
            'Total Biaya',
            'Total Item',
            'Total Vendor',
            'Item Detail',
            'Temuan Teknisi',
            'Pekerjaan Dilakukan',
            'Rekomendasi',
            'Material Dipakai',
            'No Invoice',
            'Status Invoice',
            'Status Bayar',
            'Total Invoice',
            'Metode Bayar',
            'Tgl Bayar',
            'No RAB',
            'Status RAB',
            'Total RAB',
            'Durasi (menit)',
            'Catatan',
            'Dibuat Oleh',
            'Parent WO',
            'Link GMaps',
            'Mulai Dikerjakan',
            'Selesai Dikerjakan',
        ];

        $query = WorkOrder::with([
            'type',
            'customer',
            'vendor',
            'serviceCategory',
            'creator',
            'items',
            'assignments.technician',
            'reports',
            'invoice',
            'rab',
        ]);

        if ($startDate) {
            $query->whereDate('created_at', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('created_at', '<=', $endDate);
        }

        $workOrders = $query->orderBy('created_at', 'desc')->get();

        $rows = $workOrders->map(function (WorkOrder $wo) {
            $technicians = $wo->assignments
                ->map(fn($a) => $a->technician?->name)
                ->filter()
                ->implode(', ');

            $assignmentStatuses = $wo->assignments
                ->map(fn($a) => ($a->technician?->name ?? '?') . ': ' . ($a->status->value ?? ''))
                ->implode(', ');

            $itemDetail = $wo->items
                ->map(fn($i) => "{$i->description} ({$i->quantity} x " . number_format($i->unit_price, 0, ',', '.') . ")")
                ->implode(' | ');

            $latestReport = $wo->reports->sortByDesc('submitted_at')->first();
            $inv = $wo->invoice;
            $rab = $wo->rab;

            // Gunakan string kosong '' alih-alih null untuk menghindari Google\Model stripping array keys
            return [
                $wo->wo_number ?? '',
                $wo->created_at ? $wo->created_at->format('Y-m-d H:i') : '',
                $wo->scheduled_date ? $wo->scheduled_date->format('Y-m-d') : '',
                $wo->scheduled_time ?? '',
                $wo->job_order ?? '',
                $wo->type?->name ?? '',
                $wo->serviceCategory?->name ?? '',
                $wo->status?->value ?? '',
                $wo->customer?->name ?? '',
                $wo->customer?->type instanceof \BackedEnum ? $wo->customer->type->value : ($wo->customer?->type ?? ''),
                $wo->customer?->company_name ?? '',
                $wo->customer?->phone ?? '',
                $wo->location ?? '',
                $wo->title ?? '',
                strip_tags($wo->description ?? ''),
                $wo->vendor?->name ?? '',
                $technicians ?? '',
                $assignmentStatuses ?? '',
                $wo->estimated_cost ? (float) $wo->estimated_cost : '',
                $wo->total_cost ? (float) $wo->total_cost : '',
                (float) $wo->total, // accessor: sum items
                (float) $wo->vendor_total, // accessor: sum vendor items
                $itemDetail ?? '',
                strip_tags($latestReport?->findings ?? ''),
                strip_tags($latestReport?->work_done ?? ''),
                strip_tags($latestReport?->recommendations ?? ''),
                strip_tags($latestReport?->materials_used ?? ''),
                $inv?->invoice_number ?? '',
                $inv?->status instanceof \BackedEnum ? $inv->status->value : ($inv?->status ?? ''),
                $inv?->payment_status instanceof \BackedEnum ? $inv->payment_status->value : ($inv?->payment_status ?? ''),
                $inv ? (float) $inv->total : '',
                $inv?->payment_method ?? '',
                $inv?->payment_date ? $inv->payment_date->format('Y-m-d') : '',
                $rab?->rab_number ?? '',
                $rab?->status instanceof \BackedEnum ? $rab->status->value : ($rab?->status ?? ''),
                $rab ? (float) $rab->total : '',
                $wo->duration_minutes ?? '',
                strip_tags($wo->notes ?? ''),
                $wo->creator?->name ?? '',
                $wo->parentWorkOrder?->wo_number ?? '',
                $wo->gmaps_link ?? '',
                $wo->started_at ? $wo->started_at->format('Y-m-d H:i') : '',
                $wo->completed_at ? $wo->completed_at->format('Y-m-d H:i') : '',
            ];
        })->toArray();

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, mixed>}
     */
    public static function finance(?string $startDate, ?string $endDate): array
    {
        $headers = [
            'ID Transaksi',
            'Tanggal',
            'Tipe',
            'Kategori',
            'Akun Keuangan',
            'Nominal',
            'Deskripsi',
            'No Referensi',
            'Pencatat',
            'No Invoice',
            'Status Invoice',
            'Customer',
            'No WO',
            'Judul WO',
            'PIC Pengeluaran',
            'Tgl Buat Data',
        ];

        $query = FinancialTransaction::with([
            'category',
            'financialAccount',
            'recorder',
            'invoice.workOrder.customer',
            'invoice.customer',
            'expense.workOrder',
        ]);

        if ($startDate) {
            $query->whereDate('transaction_date', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('transaction_date', '<=', $endDate);
        }

        $transactions = $query->orderBy('transaction_date', 'desc')
                              ->orderBy('created_at', 'desc')
                              ->get();

        $rows = $transactions->map(function (FinancialTransaction $tx) {
            $inv = $tx->invoice;
            $exp = $tx->expense;

            $woNumber = $inv?->workOrder?->wo_number ?? $exp?->workOrder?->wo_number ?? '';
            $woTitle = $inv?->workOrder?->title ?? $exp?->workOrder?->title ?? '';
            $customerName = $inv?->customer?->name ?? $inv?->workOrder?->customer?->name ?? '';
            $pic = $exp?->pic ?? '';

            return [
                $tx->id,
                $tx->transaction_date ? $tx->transaction_date->format('Y-m-d') : '',
                $tx->type instanceof \BackedEnum ? $tx->type->value : ($tx->type ?? ''),
                $tx->category?->name ?? '',
                $tx->financialAccount?->name ?? '',
                (float) $tx->amount,
                strip_tags($tx->description ?? ''),
                $tx->reference_number ?? '',
                $tx->recorder?->name ?? '',
                $inv?->invoice_number ?? '',
                $inv?->status instanceof \BackedEnum ? $inv->status->value : ($inv?->status ?? ''),
                $customerName,
                $woNumber,
                $woTitle,
                $pic,
                $tx->created_at ? $tx->created_at->format('Y-m-d H:i') : '',
            ];
        })->toArray();

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * @return array{headers: array<int, string>, rows: array<int, array<int, mixed>}
     */
    public static function attendance(?string $startDate, ?string $endDate): array
    {
        $headers = [
            'ID',
            'Nama Staff',
            'Role',
            'Email',
            'Phone',
            'Tanggal',
            'Jam Masuk',
            'Jam Pulang',
            'Durasi Kerja',
            'Status',
            'Catatan',
            'Latitude Masuk',
            'Longitude Masuk',
            'Latitude Pulang',
            'Longitude Pulang',
            'Tgl Buat Data',
        ];

        $query = Attendance::with(['user']);

        if ($startDate) {
            $query->whereDate('date', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('date', '<=', $endDate);
        }

        $attendances = $query->orderBy('date', 'desc')
                             ->orderBy('created_at', 'desc')
                             ->get();

        $rows = $attendances->map(function (Attendance $att) {
            return [
                $att->id,
                $att->user?->name ?? '',
                $att->user?->role instanceof \BackedEnum ? $att->user->role->value : ($att->user?->role ?? ''),
                $att->user?->email ?? '',
                $att->user?->phone ?? '',
                $att->date ? $att->date->format('Y-m-d') : '',
                $att->check_in ?? '',
                $att->check_out ?? '',
                $att->work_duration ?? '',
                $att->status instanceof \BackedEnum ? $att->status->value : ($att->status ?? ''),
                strip_tags($att->notes ?? ''),
                $att->check_in_latitude ?? '',
                $att->check_in_longitude ?? '',
                $att->check_out_latitude ?? '',
                $att->check_out_longitude ?? '',
                $att->created_at ? $att->created_at->format('Y-m-d H:i') : '',
            ];
        })->toArray();

        return ['headers' => $headers, 'rows' => $rows];
    }
}
