<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\Stock;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseController extends Controller
{
    public function index()
    {
        return view('purchase.index');
    }

    public function data()
    {
        try {
            $kapalId   = request('kapal_id');
            $query     = Purchase::with('creator')->orderBy('date', 'desc');
            if ($kapalId) $query->where('kapal_id', $kapalId);
            $purchases = $query->get()->map(fn($p) => [
                'id'            => $p->id,
                'kapal_id'      => $p->kapal_id,
                'date'          => $this->resolveDate($p)->translatedFormat('d M Y H:i'),
                'date_raw'      => $p->date->format('Y-m-d H:i:s'),
                'vendor'        => $p->vendor,
                'description'   => $p->description ?? '',
                'quantity'      => number_format($p->quantity, 0, ',', '.'),
                'quantity_raw'  => $p->quantity,
                'extra'         => number_format($p->extra, 0, ',', '.'),
                'extra_raw'     => $p->extra,
                'price'         => number_format($p->price, 0, ',', '.'),
                'price_raw'     => $p->price,
                'amount'        => number_format($p->amount, 0, ',', '.'),
                'amount_raw'    => $p->amount,
                'noted'         => $p->noted ?? '',
                'status'        => $p->status,
            ]);
            return response()->json(['data' => $purchases]);
        } catch (\Exception $e) {
            return response()->json(['data' => [], 'error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        $request->validate([
            'kapal_id'    => 'nullable|exists:kapals,id',
            'date'        => 'required|date',
            'vendor'      => 'required|string|max:255',
            'description' => 'nullable|string|max:255',
            'warna'       => 'nullable|string',
            'quantity'    => 'required|numeric|min:0.01',
            'extra'       => 'nullable|numeric|min:0',
            'price'       => 'required|numeric|min:0',
            'noted'       => 'nullable|string',
        ]);

        DB::transaction(function () use ($request) {
            $extra  = (float) ($request->extra ?? 0);
            $purchase = Purchase::create([
                'kapal_id'    => $request->kapal_id ?: null,
                'date'        => $request->date . ' ' . now()->format('H:i:s'),
                'vendor'      => $request->vendor,
                'description' => $request->description,
                'warna'       => $request->warna ?: null,
                'quantity'    => $request->quantity,
                'extra'       => $extra,
                'short'       => 0,
                'price'       => $request->price,
                'amount'      => $request->quantity * $request->price,
                'noted'       => $request->noted,
                'created_by'  => auth()->id(),
                'status'      => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            Stock::create([
                'kapal_id'       => $purchase->kapal_id,
                'date'           => $purchase->date,
                'type'           => 'purchase',
                'reference_id'   => $purchase->id,
                'reference_type' => Purchase::class,
                'party'          => $purchase->vendor,
                'warna'          => $purchase->warna,
                'qty_in'         => (float) $purchase->quantity + (float) $purchase->extra,
                'qty_out'        => 0,
            ]);
        });

        return response()->json(['message' => 'Purchase berhasil disimpan.']);
    }

    public function update(Request $request, Purchase $purchase)
    {
        if (!auth()->user()->canManage()) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk mengedit.'], 403);
        }

        $request->validate([
            'kapal_id'    => 'nullable|exists:kapals,id',
            'date'        => 'required|date',
            'vendor'      => 'required|string|max:255',
            'description' => 'nullable|string|max:255',
            'warna'       => 'nullable|string',
            'quantity'    => 'required|numeric|min:0.01',
            'extra'       => 'nullable|numeric|min:0',
            'price'       => 'required|numeric|min:0',
            'noted'       => 'nullable|string',
        ]);

        DB::transaction(function () use ($request, $purchase) {
            // Lock row so concurrent submits (double click) run one after another
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if (in_array($purchase->status, ['approved', 'paid'])) {
                Stock::removeFor($purchase);
            }

            $purchase->update([
                'kapal_id'    => $request->kapal_id ?: null,
                'date'        => $request->date . ' ' . now()->format('H:i:s'),
                'vendor'      => $request->vendor,
                'description' => $request->description,
                'warna'       => $request->warna ?: null,
                'quantity'    => $request->quantity,
                'extra'       => (float) ($request->extra ?? 0),
                'short'       => 0,
                'price'       => $request->price,
                'amount'      => $request->quantity * $request->price,
                'noted'       => $request->noted,
                'status'      => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            Stock::create([
                'kapal_id'       => $purchase->kapal_id,
                'date'           => $purchase->date,
                'type'           => 'purchase',
                'reference_id'   => $purchase->id,
                'reference_type' => Purchase::class,
                'party'          => $purchase->vendor,
                'warna'          => $purchase->warna,
                'qty_in'         => (float) $purchase->quantity + (float) $purchase->extra,
                'qty_out'        => 0,
            ]);
        });

        return response()->json(['message' => 'Purchase berhasil diupdate.']);
    }

    public function destroy(Purchase $purchase)
    {
        if (!auth()->user()->canDelete()) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk menghapus data.'], 403);
        }

        DB::transaction(function () use ($purchase) {
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if (in_array($purchase->status, ['approved', 'paid'])) {
                Stock::removeFor($purchase);
            }
            $purchase->delete();
        });

        return response()->json(['message' => 'Purchase berhasil dihapus.']);
    }

    public function approve(Purchase $purchase)
    {
        if (!auth()->user()->canApprove()) {
            return response()->json(['message' => 'Tidak memiliki akses untuk menyetujui.'], 403);
        }

        if ($purchase->status !== 'pending') {
            return response()->json(['message' => 'Purchase ini sudah diproses sebelumnya.'], 422);
        }

        $approved = DB::transaction(function () use ($purchase) {
            // Lock row and re-check status: concurrent approve must not create a second stock row
            $purchase = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($purchase->status !== 'pending') {
                return false;
            }

            $purchase->update([
                'date'        => $purchase->date->toDateString() . ' ' . now()->format('H:i:s'),
                'status'      => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            Stock::create([
                'kapal_id'       => $purchase->kapal_id,
                'date'           => $purchase->date,
                'type'           => 'purchase',
                'reference_id'   => $purchase->id,
                'reference_type' => Purchase::class,
                'party'          => $purchase->vendor,
                'warna'          => $purchase->warna,
                'qty_in'         => (float) $purchase->quantity + (float) $purchase->extra,
                'qty_out'        => 0,
            ]);

            return true;
        });

        if (!$approved) {
            return response()->json(['message' => 'Purchase ini sudah diproses sebelumnya.'], 422);
        }

        // Notify creator
        Notification::send([$purchase->created_by], 'info', 'Purchase Disetujui',
            'Purchase dari ' . $purchase->vendor . ' telah disetujui.',
            route('purchase.index'));

        return response()->json(['message' => 'Purchase berhasil disetujui.']);
    }

    public function reject(Purchase $purchase)
    {
        if (!auth()->user()->canApprove()) {
            return response()->json(['message' => 'Tidak memiliki akses.'], 403);
        }

        if ($purchase->status !== 'pending') {
            return response()->json(['message' => 'Purchase ini sudah diproses sebelumnya.'], 422);
        }

        $purchase->update(['status' => 'rejected']);

        Notification::send([$purchase->created_by], 'info', 'Purchase Ditolak',
            'Purchase dari ' . $purchase->vendor . ' telah ditolak.',
            route('purchase.index'));

        return response()->json(['message' => 'Purchase berhasil ditolak.']);
    }

    public function paid(Purchase $purchase)
    {
        if (!auth()->user()->canApprove()) {
            return response()->json(['message' => 'Tidak memiliki akses.'], 403);
        }

        if ($purchase->status !== 'approved') {
            return response()->json(['message' => 'Hanya purchase berstatus approved yang dapat ditandai paid.'], 422);
        }

        $purchase->update(['status' => 'paid']);

        return response()->json(['message' => 'Purchase berhasil ditandai sebagai paid.']);
    }

    public function trash()
    {
        return view('purchase.trash');
    }

    public function trashData()
    {
        $kapalId   = request('kapal_id');
        $query     = Purchase::onlyTrashed()->with(['creator', 'deleter'])->orderBy('date', 'desc');
        if ($kapalId) $query->where('kapal_id', $kapalId);
        $purchases = $query->get()->map(fn($p) => [
            'id'            => $p->id,
            'kapal_id'      => $p->kapal_id,
            'date'          => $this->resolveDate($p)->translatedFormat('d M Y H:i'),
            'date_raw'      => $p->date->format('Y-m-d H:i:s'),
            'vendor'        => $p->vendor,
            'description'   => $p->description ?? '',
            'quantity'      => number_format($p->quantity, 0, ',', '.'),
            'quantity_raw'  => $p->quantity,
            'price'         => number_format($p->price, 0, ',', '.'),
            'price_raw'     => $p->price,
            'amount'        => number_format($p->amount, 0, ',', '.'),
            'amount_raw'    => $p->amount,
            'noted'         => $p->noted ?? '',
            'status'        => $p->status,
            'deleted_at'    => $p->deleted_at->translatedFormat('d M Y H:i'),
            'deleted_by'    => $p->deleter?->name ?? 'N/A',
        ]);
        return response()->json(['data' => $purchases]);
    }

    public function restore($id)
    {
        if (!auth()->user()->canRestore()) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk restore data.'], 403);
        }

        $purchase = Purchase::onlyTrashed()->find($id);
        if (!$purchase) {
            return response()->json(['message' => 'Purchase tidak ditemukan.'], 404);
        }

        $purchase->restore();

        return response()->json(['message' => 'Purchase berhasil di-restore.']);
    }

    public function forceDelete($id)
    {
        if (!auth()->user()->canDelete()) {
            return response()->json(['message' => 'Anda tidak memiliki izin untuk menghapus data.'], 403);
        }

        $purchase = Purchase::onlyTrashed()->find($id);
        if (!$purchase) {
            return response()->json(['message' => 'Purchase tidak ditemukan.'], 404);
        }

        $purchase->forceDelete();

        return response()->json(['message' => 'Purchase berhasil dihapus permanen.']);
    }
}
