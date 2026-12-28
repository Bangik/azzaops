<?php

namespace App\Services;

use App\Enums\AssignmentStatus;
use App\Enums\UserRole;
use App\Enums\WorkOrderStatus;
use App\Models\WorkOrder;
use App\Models\WorkOrderAssignment;
use App\Models\WorkOrderSession;
use App\Models\Notification;
use App\Enums\NotificationType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkOrderService
{
    public function __construct(
        private readonly FcmService $fcmService
    ) {}

    public function create(array $data, int $createdBy): WorkOrder
    {
        // GET_LOCK: serialisasi pembuatan nomor WO di level koneksi (di luar
        // transaksi). Tanpa ini, dua request paralel sama-sama hitung
        // count()+1 → nomor duplikat → deadlock di unique index wo_number.
        // Lock dipegang sampai transaksi commit, agar request berikutnya
        // tidak menghitung row yang belum ter-commit.
        $lockName = 'wo_number_seq_' . now()->format('Ymd');
        $gotLock = (bool) (DB::selectOne('SELECT GET_LOCK(?, 10) AS lock_result', [$lockName])->lock_result ?? 0);
        if (!$gotLock) {
            throw new \RuntimeException('Server sibuk memproses work order lain, silakan coba lagi.');
        }

        try {
            $workOrder = DB::transaction(fn () => $this->createInTransaction($data, $createdBy), 3); // retry otomatis jika deadlock (error 40001)
        } finally {
            // Release lock apapun hasilnya (sukses, exception, atau rollback)
            DB::select('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        $this->notifyKepalaTeknisi($workOrder);

        return $workOrder;
    }

    /**
     * Core insert WO + items + invoice draft.
     * HARUS dipanggil di dalam DB::transaction milik caller.
     * Pemanggil wajib memegang GET_LOCK 'wo_number_seq_*' (via create()).
     */
    private function createInTransaction(array $data, int $createdBy): WorkOrder
    {
        $dateStr = now()->format('Ymd');
        $countToday = WorkOrder::whereDate('created_at', now())->count();
        $sequence = str_pad($countToday + 1, 4, '0', STR_PAD_LEFT);
        $woNumber = 'WO-' . $dateStr . '-' . $sequence;

        $workOrder = WorkOrder::create([
            'wo_number' => $woNumber,
            'work_order_type_id' => $data['work_order_type_id'] ?? $data['type'] ?? 1,
            'customer_id' => $data['customer_id'],
            'vendor_id' => $data['vendor_id'] ?? null,
            'service_category_id' => $data['service_category_id'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'location' => $data['location'],
            'gmaps_link' => $data['gmaps_link'] ?? null,
            'scheduled_date' => $data['scheduled_date'] ?? null,
            'scheduled_time' => $data['scheduled_time'] ?? null,
            'job_order' => $data['job_order'] ?? null,
            'status' => WorkOrderStatus::Pending,
            'parent_wo_id' => $data['parent_wo_id'] ?? null,
            'created_by' => $createdBy,
        ]);

        if (!empty($data['items'])) {
            foreach ($data['items'] as $item) {
                if (!empty($item['description'])) {
                    $qty = $item['quantity'] ?? 1;
                    $price = $item['unit_price'] ?? 0;
                    $workOrder->items()->create([
                        'description' => $item['description'],
                        'quantity' => $qty,
                        'unit' => $item['unit'] ?? null,
                        'unit_price' => $price,
                        'vendor_unit_price' => $item['vendor_unit_price'] ?? null,
                        'total_price' => $qty * $price,
                        'notes' => $item['notes'] ?? null,
                    ]);
                }
            }
        }

        // Auto create invoice draft
        $subtotal = $workOrder->items->sum('total_price');
        $discount = 0;
        $taxPercentage = (float) \App\Models\Setting::get('tax_default', 0);
        $taxAmount = $taxPercentage > 0 ? round($subtotal * $taxPercentage / 100, 2) : 0;
        $total = max(0, $subtotal + $taxAmount - $discount); // PPN dihitung dari subtotal sebelum diskon, lalu ditambahkan ke total akhir setelah dikurangi diskon

        // Nomor urut invoice disamakan dengan nomor urut WO (hanya beda prefix) agar selalu sinkron
        $invoiceNumber = 'INV-' . $dateStr . '-' . $sequence;

        $invoice = \App\Models\Invoice::create([
            'invoice_number' => $invoiceNumber,
            'work_order_id' => $workOrder->id,
            'customer_id' => $workOrder->customer_id,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax_percentage' => $taxPercentage,
            'tax_amount' => $taxAmount,
            'total' => $total,
            'status' => \App\Enums\InvoiceStatus::Draft,
            'payment_status' => \App\Enums\PaymentStatus::Unpaid,
            'paid_amount' => 0,
            'issued_by' => $createdBy,
        ]);

        foreach ($workOrder->items as $item) {
            $invoice->items()->create([
                'description' => $item['description'],
                'quantity' => $item['quantity'],
                'unit' => $item['unit'],
                'unit_price' => $item['unit_price'],
                'total_price' => $item['total_price'],
            ]);
        }

        return $workOrder;
    }

    /**
     * Notifikasi ke semua Kepala Teknisi aktif (in-app + FCM).
     * Dipanggil di luar transaksi — FCM bisa timeout, jangan tahan lock DB.
     */
    private function notifyKepalaTeknisi(WorkOrder $workOrder): void
    {
        $kepalaTeknisis = \App\Models\User::role(\App\Enums\UserRole::KepalaTeknisi)
            ->where('is_active', true)
            ->get();

        foreach ($kepalaTeknisis as $kt) {
            // In-app Notification
            Notification::create([
                'user_id' => $kt->id,
                'type' => NotificationType::WorkOrderNew,
                'title' => 'Work Order Baru',
                'body' => "Perintah kerja baru dibuat: {$workOrder->title} ({$workOrder->wo_number})",
                'data' => ['work_order_id' => $workOrder->id],
                'is_read' => false,
            ]);

            // FCM push
            if ($kt->fcm_token) {
                $this->fcmService->sendToToken(
                    $kt->fcm_token,
                    'Work Order Baru',
                    "Perintah kerja baru: {$workOrder->title} ({$workOrder->wo_number})",
                    ['work_order_id' => $workOrder->id]
                );
            }
        }
    }

    public function update(WorkOrder $workOrder, array $data): WorkOrder
    {
        return DB::transaction(function () use ($workOrder, $data) {
            $workOrder->update([
                'work_order_type_id' => $data['work_order_type_id'] ?? $workOrder->work_order_type_id,
                'customer_id' => $data['customer_id'],
                'vendor_id' => $data['vendor_id'] ?? null,
                'service_category_id' => $data['service_category_id'],
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'location' => $data['location'],
                'gmaps_link' => $data['gmaps_link'] ?? null,
                'scheduled_date' => $data['scheduled_date'] ?? null,
                'scheduled_time' => $data['scheduled_time'] ?? null,
                'job_order' => $data['job_order'] ?? null,
            ]);

            // Sync items (delete existing and recreate for simplicity)
            if (isset($data['items'])) {
                $workOrder->items()->delete();
                foreach ($data['items'] as $item) {
                    if (!empty($item['description'])) {
                        $qty = $item['quantity'] ?? 1;
                        $price = $item['unit_price'] ?? 0;
                        $workOrder->items()->create([
                            'description' => $item['description'],
                            'quantity' => $qty,
                            'unit' => $item['unit'] ?? null,
                            'unit_price' => $price,
                            'vendor_unit_price' => $item['vendor_unit_price'] ?? null,
                            'total_price' => $qty * $price,
                            'notes' => $item['notes'] ?? null,
                        ]);
                    }
                }
            }

            // Sync with draft invoice if exists
            $invoice = $workOrder->invoice;
            if ($invoice && $invoice->status === \App\Enums\InvoiceStatus::Draft) {
                $subtotal = $workOrder->items->sum('total_price');
                $discountValue = $invoice->discount_value;
                $discountType = $invoice->discount_type;
                if ($discountType === 'percent') {
                    $discount = round($subtotal * $discountValue / 100, 2);
                } else {
                    $discount = $discountValue;
                }
                $discount = min($subtotal, $discount);

                $taxPercentage = (float) $invoice->tax_percentage;
                $taxAmount = $taxPercentage > 0 ? round($subtotal * $taxPercentage / 100, 2) : 0;
                $total = max(0, $subtotal + $taxAmount - $discount);

                $invoice->update([
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'tax_amount' => $taxAmount,
                    'total' => $total,
                ]);

                $invoice->items()->delete();
                foreach ($workOrder->items as $item) {
                    $invoice->items()->create([
                        'description' => $item->description,
                        'quantity' => $item->quantity,
                        'unit' => $item->unit,
                        'unit_price' => $item->unit_price,
                        'total_price' => $item->total_price,
                    ]);
                }
            }

            return $workOrder;
        });
    }

    public function assign(WorkOrder $workOrder, array $technicianIds, int $assignedBy): void
    {
        DB::transaction(function () use ($workOrder, $technicianIds, $assignedBy) {
            // Delete existing pending assignments if any, or just create new ones
            $workOrder->assignments()->where('status', AssignmentStatus::Pending)->delete();

            foreach ($technicianIds as $techId) {
                WorkOrderAssignment::create([
                    'work_order_id' => $workOrder->id,
                    'technician_id' => $techId,
                    'assigned_by' => $assignedBy,
                    'status' => AssignmentStatus::Pending,
                    'assigned_at' => now(),
                ]);
            }

            // Update Work Order Status
            $workOrder->update(['status' => WorkOrderStatus::Assigned]);
        }, 3); // retry otomatis jika deadlock (error 40001)

        // Notifikasi di luar transaksi — FCM timeout tidak lagi menahan lock DB.
        foreach ($technicianIds as $techId) {
            Notification::create([
                'user_id' => $techId,
                'type' => NotificationType::WorkOrderAssigned,
                'title' => 'Pekerjaan Baru Ditugaskan',
                'body' => "Anda telah ditugaskan untuk pekerjaan: {$workOrder->title} ({$workOrder->wo_number})",
                'data' => ['work_order_id' => $workOrder->id],
                'is_read' => false,
            ]);

            $tech = \App\Models\User::find($techId);
            if ($tech && $tech->fcm_token) {
                $this->fcmService->sendToToken(
                    $tech->fcm_token,
                    'Pekerjaan Baru Ditugaskan',
                    "Anda telah ditugaskan untuk pekerjaan: {$workOrder->title} ({$workOrder->wo_number})",
                    ['work_order_id' => $workOrder->id]
                );
            }
        }
    }

    public function continueFromChecking(WorkOrder $workOrder, array $newWoData, int $createdBy): WorkOrder
    {
        // Lock nomor WO sama seperti create() — cegah nomor duplikat/deadlock
        $lockName = 'wo_number_seq_' . now()->format('Ymd');
        $gotLock = (bool) (DB::selectOne('SELECT GET_LOCK(?, 10) AS lock_result', [$lockName])->lock_result ?? 0);
        if (!$gotLock) {
            throw new \RuntimeException('Server sibuk memproses work order lain, silakan coba lagi.');
        }

        try {
            $newWo = DB::transaction(function () use ($workOrder, $newWoData, $createdBy) {
                // 1. Update checking invoice to 0
                $invoice = $workOrder->invoice;
                if ($invoice) {
                    $invoice->update([
                        'subtotal' => 0,
                        'discount' => 0,
                        'tax_percentage' => 0,
                        'tax_amount' => 0,
                        'total' => 0,
                        'paid_amount' => 0,
                        'status' => \App\Enums\InvoiceStatus::Paid,
                        'payment_status' => \App\Enums\PaymentStatus::Paid,
                        'payment_date' => now()->toDateString(),
                        'payment_method' => 'promo/free',
                        'notes' => 'Pengecekan gratis karena dilanjutkan ke pengerjaan ' . ($newWoData['title'] ?? ''),
                    ]);
                    $invoice->items()->update([
                        'unit_price' => 0,
                        'total_price' => 0,
                    ]);
                }

                // 2. Mark current WO completed
                $workOrder->update([
                    'status' => WorkOrderStatus::Completed,
                    'completed_at' => now(),
                ]);

                // 3. Create the new follow-up Work Order (core, tanpa lock/notif — sudah dipegang caller)
                $newWoData['parent_wo_id'] = $workOrder->id;
                $newWoData['customer_id'] = $workOrder->customer_id;
                $newWoData['location'] = $newWoData['location'] ?? $workOrder->location;
                $newWoData['gmaps_link'] = $newWoData['gmaps_link'] ?? $workOrder->gmaps_link;

                return $this->createInTransaction($newWoData, $createdBy);
            });
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        $this->notifyKepalaTeknisi($newWo);

        return $newWo;
    }

    public function startSession(WorkOrder $workOrder, ?int $technicianId = null, ?WorkOrderStatus $status = null): WorkOrderSession
    {
        return DB::transaction(function () use ($workOrder, $technicianId, $status) {
            $activeSession = $workOrder->sessions()->whereNull('ended_at')->first();

            if (!$activeSession) {
                $activeSession = WorkOrderSession::create([
                    'work_order_id' => $workOrder->id,
                    'technician_id' => $technicianId,
                    'started_at' => now(),
                ]);
            }

            $updateData = [];

            if (!$workOrder->started_at) {
                $updateData['started_at'] = now();
            }

            if ($status && $workOrder->status !== $status) {
                $updateData['status'] = $status;
            }

            if (!empty($updateData)) {
                $workOrder->update($updateData);
            }

            return $activeSession;
        });
    }

    public function pauseSession(WorkOrder $workOrder, ?int $technicianId = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($workOrder, $technicianId, $reason) {
            $activeSessions = $workOrder->sessions()->whereNull('ended_at')->get();

            foreach ($activeSessions as $session) {
                $session->update([
                    'ended_at' => now(),
                    'notes' => $reason,
                ]);
            }

            $workOrder->update(['status' => WorkOrderStatus::Pending]);

            // Notify managers about paused work
            $managers = \App\Models\User::whereIn('role', [UserRole::SuperAdmin, UserRole::Admin, UserRole::KepalaTeknisi])
                ->where('is_active', true)
                ->get();

            $technicianName = $technicianId ? (\App\Models\User::find($technicianId)?->name ?? 'Teknisi') : 'Teknisi';
            $bodyReason = $reason ? " Alasan: {$reason}" : '';

            foreach ($managers as $manager) {
                Notification::create([
                    'user_id' => $manager->id,
                    'type' => NotificationType::WorkOrderUpdated,
                    'title' => 'Pekerjaan Ditunda (Pending)',
                    'body' => "Pekerjaan {$workOrder->wo_number} ditunda oleh {$technicianName}.{$bodyReason}",
                    'data' => ['work_order_id' => $workOrder->id],
                    'is_read' => false,
                ]);
            }
        });
    }

    public function endSession(WorkOrder $workOrder): void
    {
        DB::transaction(function () use ($workOrder) {
            $workOrder->sessions()->whereNull('ended_at')->update([
                'ended_at' => now(),
            ]);
        });
    }
}
