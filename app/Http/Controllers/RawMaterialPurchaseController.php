<?php

namespace App\Http\Controllers;

use App\Models\Check;
use App\Models\CheckAllocation;
use App\Models\Magazine;
use App\Models\PurchasePaymentDocument;
use App\Models\RawMaterialPurchase;
use App\Models\RawMaterialPurchaseItem;
use App\Models\RawMaterial;
use App\Models\RawMaterialStockMovement;
use App\Models\StockMovementDetail;
use App\Models\Supplier;
use App\Models\Traite;
use App\Traits\ReversesClientPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Yajra\DataTables\Facades\DataTables;

class RawMaterialPurchaseController extends Controller
{
    use ReversesClientPayments;

    public function __construct()
    {
        $this->middleware('can:view_raw_material_purchases')->only(['index', 'show', 'getStatistics', 'generatePdf', 'getPurchaseDetails', 'getAvailableChecks', 'getAvailableTraites']);
        $this->middleware('can:create_raw_material_purchases')->only(['create', 'store', 'showReceiptForm', 'processReceipt', 'addPayment', 'storeCheck', 'updatePaymentStatus']);
    }

    public function index(Request $request)
    {
        if ($request->ajax()) {
            $query = DB::table('suppliers')
                ->join('raw_material_purchases', 'suppliers.supplier_id', '=', 'raw_material_purchases.supplier_id')
                ->select(
                    'suppliers.supplier_id',
                    'suppliers.balance',
                    DB::raw('COALESCE(suppliers.company_name, suppliers.full_name) as supplier_name'),
                    DB::raw('COUNT(raw_material_purchases.purchase_id) as purchases_count'),
                    DB::raw('SUM(raw_material_purchases.final_amount) as total_amount'),
                    DB::raw('SUM(raw_material_purchases.paid_amount) as total_paid'),
                    DB::raw('SUM(raw_material_purchases.final_amount - raw_material_purchases.paid_amount) as total_rest'),
                    DB::raw('SUM(CASE WHEN raw_material_purchases.payment_status = \'pending\' THEN 1 ELSE 0 END) as pending_count'),
                    DB::raw('SUM(CASE WHEN raw_material_purchases.payment_status = \'partial\' THEN 1 ELSE 0 END) as partial_count'),
                    DB::raw('SUM(CASE WHEN raw_material_purchases.payment_status = \'paid\' THEN 1 ELSE 0 END) as paid_count')
                )
                ->whereNull('suppliers.deleted_at')
                ->groupBy('suppliers.supplier_id', 'suppliers.balance', 'suppliers.company_name', 'suppliers.full_name');

            if ($request->filled('supplier_id')) {
                $query->where('suppliers.supplier_id', $request->supplier_id);
            }

            if ($request->filled('payment_status')) {
                $query->where('raw_material_purchases.payment_status', $request->payment_status);
            }

            if ($request->filled('date_from')) {
                $query->whereDate('raw_material_purchases.purchase_date', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('raw_material_purchases.purchase_date', '<=', $request->date_to);
            }

            return DataTables::of($query)
                ->addIndexColumn()
                ->addColumn('total_amount_display', function ($row) {
                    return number_format($row->total_amount, 2, ',', '.') . ' DH';
                })
                ->addColumn('total_paid_display', function ($row) {
                    return '<span class="text-success fw-bold">' . number_format($row->total_paid, 2, ',', '.') . ' DH</span>';
                })
                ->addColumn('total_rest_display', function ($row) {
                    $actualRest = max((float) $row->total_rest, max(0, (float) ($row->balance ?? 0)));
                    $class = $actualRest > 0 ? 'text-danger' : 'text-success';
                    return '<span class="' . $class . ' fw-bold">' . number_format($actualRest, 2, ',', '.') . ' DH</span>';
                })
                ->addColumn('balance_display', function ($row) {
                    $b = (float) $row->balance;
                    if ($b < -0.01) {
                        return '<span class="text-success fw-bold">' . number_format(abs($b), 2, ',', '.') . ' DH <small>(crédit)</small></span>';
                    } elseif ($b > 0.01) {
                        return '<span class="text-danger fw-bold">' . number_format($b, 2, ',', '.') . ' DH <small>(dû)</small></span>';
                    }
                    return '<span class="text-muted">0,00 DH</span>';
                })
                ->addColumn('status_summary', function ($row) {
                    $badges = '';
                    if ($row->paid_count > 0)    $badges .= '<span class="badge bg-success me-1">' . $row->paid_count . ' payé</span>';
                    if ($row->partial_count > 0) $badges .= '<span class="badge bg-info me-1">' . $row->partial_count . ' avance</span>';
                    if ($row->pending_count > 0) $badges .= '<span class="badge bg-warning me-1">' . $row->pending_count . ' impayé</span>';
                    return $badges ?: '<span class="badge bg-secondary">-</span>';
                })
                ->addColumn('action', function ($row) {
                    $actualRest = max((float) $row->total_rest, max(0, (float) ($row->balance ?? 0)));
                    $hasUnpaid = ($actualRest > 0);
                    $btn = '<div class="d-flex gap-1 justify-content-center">';
                    $btn .= '<button type="button" class="btn btn-sm btn-primary view-supplier-btn"
                                data-id="' . $row->supplier_id . '"
                                data-name="' . htmlspecialchars($row->supplier_name, ENT_QUOTES) . '"
                                data-balance="' . (float) $row->balance . '"
                                title="Voir les achats">
                                <i class="fas fa-eye"></i>
                            </button>';
                    if ($hasUnpaid) {
                        $btn .= '<button type="button" class="btn btn-sm btn-success pay-supplier-btn"
                                    data-id="' . $row->supplier_id . '"
                                    data-name="' . htmlspecialchars($row->supplier_name, ENT_QUOTES) . '"
                                    data-rest="' . $actualRest . '"
                                    data-balance="' . (float) $row->balance . '"
                                    title="Payer (distribution FIFO)">
                                    <i class="fas fa-money-bill-wave"></i>
                                </button>';
                    }
                    $btn .= '</div>';
                    return $btn;
                })
                ->rawColumns(['total_paid_display', 'total_rest_display', 'balance_display', 'status_summary', 'action'])
                ->make(true);
        }

        $suppliers = Supplier::where('is_active', true)->get();
        $materials = RawMaterial::where('is_active', true)->get();
        $magazines = Magazine::where('is_active', true)->get();

        return view('pages.raw-material-purchases.index', compact('suppliers', 'materials', 'magazines'));
    }

    /**
     * Cartes de statistiques de la liste des achats. Reprend exactement les filtres
     * du tableau (fournisseur, statut, période) pour que les cartes et les lignes
     * parlent toujours du même ensemble d'achats.
     */
    public function getStatistics(Request $request)
    {
        $query = DB::table('raw_material_purchases as p')
            ->join('suppliers as s', 's.supplier_id', '=', 'p.supplier_id')
            ->whereNull('s.deleted_at');

        if ($request->filled('supplier_id')) {
            $query->where('p.supplier_id', $request->supplier_id);
        }

        if ($request->filled('payment_status')) {
            $query->where('p.payment_status', $request->payment_status);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('p.purchase_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('p.purchase_date', '<=', $request->date_to);
        }

        // Agrégé par fournisseur, comme le tableau: sa colonne "Reste" retient le
        // plus grand du reste calculé sur les achats et du solde dû au fournisseur.
        // Sommer ligne à ligne donnerait un total qui ne colle pas à la colonne.
        $perSupplier = $query->select(
            'p.supplier_id',
            's.balance',
            DB::raw('COUNT(*) as purchases_count'),
            DB::raw('COALESCE(SUM(p.final_amount), 0) as total_amount'),
            DB::raw('COALESCE(SUM(p.paid_amount), 0) as total_paid'),
            DB::raw('COALESCE(SUM(p.final_amount - p.paid_amount), 0) as total_rest'),
            DB::raw("SUM(CASE WHEN p.payment_status = 'pending' THEN 1 ELSE 0 END) as pending_count"),
            DB::raw("SUM(CASE WHEN p.payment_status = 'partial' THEN 1 ELSE 0 END) as partial_count"),
            DB::raw("SUM(CASE WHEN p.payment_status = 'paid' THEN 1 ELSE 0 END) as paid_count"),
            DB::raw('SUM(CASE WHEN p.actual_delivery_date IS NULL THEN 1 ELSE 0 END) as not_delivered_count')
        )
            ->groupBy('p.supplier_id', 's.balance')
            ->get();

        $purchases = $suppliers = $pending = $partial = $paid = $notDelivered = 0;
        $totalAmount = $totalPaid = $totalRest = $totalDue = 0.0;

        foreach ($perSupplier as $row) {
            $suppliers++;
            $purchases    += (int) $row->purchases_count;
            $pending      += (int) $row->pending_count;
            $partial      += (int) $row->partial_count;
            $paid         += (int) $row->paid_count;
            $notDelivered += (int) $row->not_delivered_count;

            $rest = (float) $row->total_rest;
            $totalAmount += (float) $row->total_amount;
            $totalPaid   += (float) $row->total_paid;
            $totalRest   += max(0, $rest);
            $totalDue    += max($rest, max(0, (float) $row->balance));
        }

        return response()->json([
            'success' => true,
            'data' => [
                'purchases'      => $purchases,
                'suppliers'      => $suppliers,
                'pending'        => $pending,
                'partial'        => $partial,
                'paid'           => $paid,
                'unpaid'         => $pending + $partial,
                'not_delivered'  => $notDelivered,
                'total_amount'   => $totalAmount,
                'total_paid'     => $totalPaid,
                // total_due = ce qu'affiche la colonne "Reste"; total_rest = ce qui
                // reste réellement imputé aux achats, hors solde fournisseur.
                'total_rest'     => $totalDue,
                'purchases_rest' => $totalRest,
                'paid_percent'   => $totalAmount > 0 ? round(($totalPaid / $totalAmount) * 100, 1) : 0,
            ],
        ]);
    }

    public function getSupplierPurchasesList(Request $request, $supplierId)
    {
        $supplier = Supplier::findOrFail($supplierId);

        $query = RawMaterialPurchase::where('supplier_id', $supplierId);

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('purchase_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('purchase_date', '<=', $request->date_to);
        }

        $purchases = $query->with('paymentDocuments')->orderBy('purchase_date', 'asc')->orderBy('purchase_id', 'asc')->get();

        $isAdmin = auth()->user() && auth()->user()->isAdmin();

        $data = $purchases->map(function ($purchase) use ($isAdmin) {
            $rest = $purchase->final_amount - $purchase->total_paid;
            $deleteBlockReason = ($purchase->actual_delivery_date && !$isAdmin)
                ? 'Impossible de supprimer une commande déjà livrée.'
                : null;

            return [
                'purchase_id'          => $purchase->purchase_id,
                'purchase_number'      => $purchase->purchase_number,
                'purchase_date'        => $purchase->purchase_date->format('d/m/Y'),
                'final_amount'         => (float) $purchase->final_amount,
                'total_paid'           => (float) $purchase->total_paid,
                'rest_amount'          => (float) $rest,
                'final_amount_display' => number_format($purchase->final_amount, 2, ',', '.'),
                'total_paid_display'   => number_format($purchase->total_paid, 2, ',', '.'),
                'rest_amount_display'  => number_format($rest, 2, ',', '.'),
                'rest_class'           => $rest > 0 ? 'text-danger' : 'text-success',
                'payment_status'       => $purchase->payment_status,
                'payment_status_label' => $purchase->payment_status_label,
                'show_url'             => route('raw-material-purchases.show', $purchase->purchase_id),
                'edit_url'             => route('raw-material-purchases.edit', $purchase->purchase_id),
                'delete_url'           => route('raw-material-purchases.destroy', $purchase->purchase_id),
                'can_delete'           => !$deleteBlockReason,
                'delete_block_reason'  => $deleteBlockReason,
                'delete_warning'       => $purchase->delete_warning,
            ];
        });

        return response()->json([
            'success'  => true,
            'supplier' => $supplier->display_name,
            'balance'  => (float) $supplier->balance,
            'data'     => $data,
        ]);
    }

    public function distributeSupplierPayment(Request $request, $supplierId)
    {
        $request->validate($this->distributionRules());

        $supplier = Supplier::findOrFail($supplierId);

        DB::beginTransaction();
        try {
            $payload = $this->distributionPayload($request);
            $result  = $this->createDistributedPayment($supplier, $payload);

            DB::commit();

            return response()->json([
                'success'          => true,
                'message'          => $this->distributionMessage($result),
                'payment_group_id' => $result['group_id'],
                'allocations'      => array_map(fn($a) => [
                    'purchase_number' => $a['purchase']->purchase_number,
                    'amount'          => number_format($a['amount'], 2, ',', '.'),
                ], $result['allocations']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Erreur: ' . $e->getMessage()], 500);
        }
    }

    /**
     * A distribution is a single payment: replacing it means undoing every
     * document it produced and re-spreading the new amount from scratch.
     */
    public function updatePaymentGroup(Request $request, $groupId)
    {
        $request->validate($this->distributionRules());

        $docs = PurchasePaymentDocument::forGroup($groupId)->with('purchase')->get();
        if ($docs->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Paiement introuvable.'], 404);
        }

        $supplier = Supplier::findOrFail($docs->first()->purchase->supplier_id);
        $previous = $docs->first();

        DB::beginTransaction();
        try {
            // Keep the file, the check and the traite of the payment being edited
            // unless the form supplies new ones.
            $payload = $this->distributionPayload($request, $previous);

            $this->reversePaymentGroup($docs, $supplier, false);
            $supplier->refresh();

            $result = $this->createDistributedPayment($supplier, $payload, $groupId, $previous->document_number);

            DB::commit();

            return response()->json([
                'success'          => true,
                'message'          => 'Paiement modifié — ' . $this->distributionMessage($result),
                'payment_group_id' => $groupId,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Erreur: ' . $e->getMessage()], 500);
        }
    }

    public function deletePaymentGroup($groupId)
    {
        $docs = PurchasePaymentDocument::forGroup($groupId)->with('purchase')->get();
        if ($docs->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Paiement introuvable.'], 404);
        }

        $supplier = Supplier::findOrFail($docs->first()->purchase->supplier_id);
        $total    = (float) $docs->sum('amount');
        $actualTotal = (float) $docs->sum(fn($doc) => $doc->actual_amount);
        $count    = $docs->count();

        DB::beginTransaction();
        try {
            $this->reversePaymentGroup($docs, $supplier, true);
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Paiement de ' . number_format($actualTotal ?: $total, 2, ',', '.')
                    . ' DH supprimé (' . $count . ' achat(s) remis à découvert).',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Erreur: ' . $e->getMessage()], 500);
        }
    }

    /**
     * A chèque / traite that came back unpaid. Flagging it rejected undoes the
     * payment it stood for: the purchases it covered go back to impayé and the
     * amount returns to the supplier balance.
     */
    public function rejectPaymentDocument($documentId)
    {
        $doc = PurchasePaymentDocument::with('purchase')->findOrFail($documentId);

        if (!in_array($doc->payment_method, ['check', 'traite'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Seuls les paiements par chèque ou traite peuvent être marqués impayés.',
            ], 400);
        }

        if (!$doc->purchase) {
            return response()->json(['success' => false, 'message' => 'Achat introuvable pour ce paiement.'], 404);
        }

        // A distributed payment bounces as a whole: every purchase it covered
        // loses it, not just the one the rejection was triggered from.
        $docs = $doc->payment_group_id
            ? PurchasePaymentDocument::forGroup($doc->payment_group_id)->with('purchase')->orderBy('document_id')->get()
            : collect([$doc]);

        $supplier = Supplier::findOrFail($doc->purchase->supplier_id);
        $total    = (float) $docs->sum(fn($d) => $d->actual_amount);
        $label    = $doc->payment_method === 'check' ? 'Chèque' : 'Traite';

        DB::beginTransaction();
        try {
            $checkIds  = $docs->pluck('check_id')->filter()->unique();
            $traiteIds = $docs->pluck('traite_id')->filter()->unique();

            // Read where the chèque / traite stood before anything is undone: the
            // reversal below already flags it bounced, and a client credit may only be
            // taken back if it had not been taken back before.
            $checkStatusBefore  = Check::whereIn('check_id', $checkIds)->pluck('status', 'check_id');
            $traiteStatusBefore = Traite::whereIn('traite_id', $traiteIds)->pluck('status', 'traite_id');

            // A purchase paid at creation was never booked into the balance, so the
            // reversal has nothing to give back for it — its amount has to be booked
            // as owed now that the payment fell through.
            $toBook = $docs->filter(fn($d) => $d->purchase
                    && (float) $d->amount > 0.005
                    && !$this->purchaseTracksBalance($supplier->supplier_id, $d->purchase_id))
                ->map(fn($d) => ['purchase' => $d->purchase, 'amount' => (float) $d->amount])
                ->values();

            $this->reversePaymentGroup($docs, $supplier, true);
            $supplier->refresh();

            foreach ($toBook as $booking) {
                $purchase        = $booking['purchase'];
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance + $booking['amount'];
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => $booking['amount'],
                    'type'             => 'purchase_unpaid',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => "Achat #{$purchase->purchase_number} impayé suite au rejet du paiement: "
                        . number_format($booking['amount'], 2, ',', '.') . ' DH remis au solde fournisseur',
                    'created_by'       => auth()->id(),
                ]);
                $supplier->refresh();
            }

            // The reversal only bounces the chèque it reaches through its allocation;
            // a rejection must flag the chèque / traite whatever state it is in. A
            // chèque that came from a client was credited to that client when it was
            // received, so the client is debited again here — exactly as the chèques
            // module does when the same chèque is rejected from there.
            $refunded = 0.0;

            foreach (Check::whereIn('check_id', $checkIds)->get() as $check) {
                $refunded += $this->reverseClientCreditOnce($check, $checkStatusBefore[$check->check_id] ?? null);
                $check->update(['status' => 'bounced']);
            }

            foreach (Traite::whereIn('traite_id', $traiteIds)->get() as $traite) {
                $refunded += $this->reverseClientCreditOnce($traite, $traiteStatusBefore[$traite->traite_id] ?? null);
                $traite->update(['status' => 'bounced']);
            }

            DB::commit();

            $message = $label . ' marqué impayé — paiement de ' . number_format($total, 2, ',', '.')
                . ' DH annulé : ' . $docs->count() . ' achat(s) remis à impayé et le montant est revenu au solde fournisseur.';

            if ($refunded > 0.005) {
                $message .= ' ' . number_format($refunded, 2, ',', '.')
                    . ' DH ont également été retirés du solde du client qui a remis ce paiement.';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Erreur: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Take back the client credit of a chèque / traite being flagged impayé. One that
     * was already impayé (rejected from the chèques module, say) had its credit taken
     * back then, so it must not be debited a second time.
     */
    private function reverseClientCreditOnce($instrument, ?string $statusBefore): float
    {
        if (in_array($statusBefore, ['bounced', 'cancelled'], true)) {
            return 0.0;
        }

        return $this->reverseBouncedClientCredit($instrument);
    }

    /** Payment detail for the edit modal: the total paid and the purchases it covers. */
    public function getPaymentGroup($groupId)
    {
        $docs = PurchasePaymentDocument::forGroup($groupId)->with('purchase')->orderBy('document_id')->get();
        if ($docs->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Paiement introuvable.'], 404);
        }

        $first = $docs->first();

        return response()->json([
            'success' => true,
            'data'    => [
                'payment_group_id' => $groupId,
                'document_number'  => $first->document_number,
                'payment_method'   => $first->payment_method,
                'payment_date'     => $first->payment_date ? $first->payment_date->format('Y-m-d') : '',
                'notes'            => $first->notes ?? '',
                'check_id'         => $first->check_id,
                'traite_id'        => $first->traite_id,
                'total_amount'     => (float) $docs->sum(fn($doc) => $doc->actual_amount),
                'purchases'        => $docs->map(fn($d) => [
                    'purchase_id'     => $d->purchase_id,
                    'purchase_number' => $d->purchase ? $d->purchase->purchase_number : '—',
                    'amount'          => (float) $d->amount,
                    'amount_display'  => number_format($d->amount, 2, ',', '.'),
                ])->values(),
            ],
        ]);
    }

    private function distributionRules(): array
    {
        return [
            'amount'          => 'required|numeric|min:0.01',
            'payment_method'  => 'required|in:cash,bank_transfer,check,credit_card,traite',
            'payment_date'    => 'required|date',
            'notes'           => 'nullable|string',
            'check_id'        => 'nullable|exists:checks,check_id',
            'payment_file'    => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'traite_id'       => 'nullable|exists:traites,traite_id',
            'traite_number'   => 'nullable|string|max:50',
            'traite_due_date' => 'nullable|date',
            'traite_bank'     => 'nullable|string|max:100',
        ];
    }

    /**
     * Normalise the form into the values the distribution needs. When editing an
     * existing payment, its file / check / traite carry over unless replaced.
     */
    private function distributionPayload(Request $request, ?PurchasePaymentDocument $previous = null): array
    {
        $filePath         = $previous ? $previous->file_path : null;
        $originalFilename = $previous ? $previous->original_filename : null;

        if ($request->hasFile('payment_file')) {
            if ($previous && $previous->file_path) {
                Storage::disk('public')->delete($previous->file_path);
            }
            $file             = $request->file('payment_file');
            $originalFilename = $file->getClientOriginalName();
            $filePath         = $file->store('payment-documents/' . date('Y/m'), 'public');
        }

        $method = $request->payment_method;

        return [
            'amount'            => (float) $request->amount,
            'payment_method'    => $method,
            'payment_date'      => $request->payment_date,
            'notes'             => $request->notes,
            'check_id'          => $request->check_id ?: ($previous && $method === 'check' ? $previous->check_id : null),
            'traite_id'         => $request->traite_id ?: ($previous && $method === 'traite' ? $previous->traite_id : null),
            'traite_number'     => $request->traite_number,
            'traite_due_date'   => $request->traite_due_date,
            'traite_bank'       => $request->traite_bank,
            'file_path'         => $filePath,
            'original_filename' => $originalFilename,
        ];
    }

    /**
     * Spread one payment over the supplier's unpaid purchases (FIFO). Every
     * document written shares a payment_group_id and a document number so the
     * whole thing reads — and is edited — as the single payment it is.
     *
     * Must run inside a transaction.
     */
    private function createDistributedPayment(Supplier $supplier, array $p, ?string $groupId = null, ?string $documentNumber = null): array
    {
        $purchases = RawMaterialPurchase::where('supplier_id', $supplier->supplier_id)
            ->where('payment_status', '!=', 'paid')
            ->orderBy('purchase_date', 'asc')
            ->orderBy('purchase_id', 'asc')
            ->get();

        $requestedAmount = (float) $p['amount'];
        $remainingBudget = $requestedAmount;
        $allocations     = [];

        foreach ($purchases as $purchase) {
            if ($remainingBudget <= 0) break;
            $purchaseRest = (float) $purchase->final_amount - (float) $purchase->total_paid;
            if ($purchaseRest <= 0) continue;
            $allocated = min($remainingBudget, $purchaseRest);
            $allocations[] = ['purchase' => $purchase, 'amount' => $allocated];
            $remainingBudget -= $allocated;
        }

        // Anything left over (no unpaid purchase to absorb it, or an overpayment) goes
        // straight to the supplier balance — e.g. old debit balances tracked before
        // purchases existed in the app.
        $balanceAmount      = $remainingBudget > 0.005 ? $remainingBudget : 0;
        $newSupplierBalance = null;

        $groupId        = $groupId ?: (string) Str::uuid();
        $documentNumber = $documentNumber ?: PurchasePaymentDocument::generateDocumentNumber();

        // Resolve check upfront
        $check = null;
        if ($p['payment_method'] === 'check') {
            if (!$p['check_id']) {
                throw new \RuntimeException('Veuillez sélectionner un chèque.');
            }
            $check = Check::findOrFail($p['check_id']);
        }

        // Handle traite upfront (existing traite selected → mark paid; new → create as paid)
        $traiteId = null;
        if ($p['payment_method'] === 'traite') {
            if ($p['traite_id']) {
                $traite = Traite::findOrFail($p['traite_id']);
                $traite->status       = 'paid';
                $traite->amount       = $requestedAmount;
                $traite->payment_date = now();
                $traite->save();
                $traiteId = $traite->traite_id;
            } else {
                $traiteNumber    = $p['traite_number'] ?: ('TR-FOUR-' . date('Ymd') . '-' . str_pad(Traite::count() + 1, 4, '0', STR_PAD_LEFT));
                $purchaseNumbers = implode(', ', array_map(fn($a) => $a['purchase']->purchase_number, $allocations));
                $traiteNotes     = 'Traite fournisseur – ' . $supplier->display_name . ' – '
                    . ($purchaseNumbers ? 'achats: ' . $purchaseNumbers : 'solde fournisseur');
                $newTraite = Traite::create([
                    'traite_number' => $traiteNumber,
                    'order_id'      => null,
                    'client_id'     => null,
                    'amount'        => $requestedAmount,
                    'issue_date'    => $p['payment_date'],
                    'due_date'      => $p['traite_due_date'] ?? $p['payment_date'],
                    'bank_name'     => $p['traite_bank'],
                    'notes'         => $traiteNotes,
                    'status'        => 'paid',
                    'payment_date'  => now(),
                    'created_by'    => auth()->id(),
                ]);
                $traiteId = $newTraite->traite_id;
            }
        }

        $firstAllocation = true;
        foreach ($allocations as $alloc) {
            $purchase = $alloc['purchase'];
            $amount   = $alloc['amount'];
            $actualAmount = $amount + ($firstAllocation ? $balanceAmount : 0);
            $firstAllocation = false;

            PurchasePaymentDocument::create([
                'purchase_id'       => $purchase->purchase_id,
                'document_number'   => $documentNumber,
                'payment_group_id'  => $groupId,
                'document_type'     => $p['payment_method'],
                'check_id'          => $check ? $check->check_id : null,
                'traite_id'         => $traiteId,
                'file_path'         => $p['file_path'],
                'original_filename' => $p['original_filename'],
                'amount'            => $amount,
                'paid_amount'       => $actualAmount,
                'payment_method'    => $p['payment_method'],
                'payment_date'      => $p['payment_date'],
                'notes'             => $p['notes'] ?? ('Paiement groupé – ' . $supplier->display_name),
                'uploaded_by'       => auth()->id(),
            ]);

            if ($check) {
                CheckAllocation::create([
                    'check_id'         => $check->check_id,
                    'purchase_id'      => $purchase->purchase_id,
                    'allocated_amount' => $amount,
                    'notes'            => 'Distribution paiement – ' . $purchase->purchase_number,
                ]);
            }

            // total_paid accessor already includes the doc created above
            $newPaid   = (float) $purchase->total_paid;
            $newStatus = $newPaid >= (float) $purchase->final_amount - 0.01 ? 'paid' : ($newPaid > 0 ? 'partial' : 'pending');
            $purchase->update(['paid_amount' => $newPaid, 'payment_status' => $newStatus]);

            // Update supplier balance for tracked purchases
            if ($this->purchaseTracksBalance($supplier->supplier_id, $purchase->purchase_id) && $amount > 0.005) {
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance - $amount;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => -$amount,
                    'type'             => 'payment_added',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => "Paiement groupé achat #{$purchase->purchase_number}: " . number_format($amount, 2) . " DH",
                    'created_by'       => auth()->id(),
                ]);
                $supplier->refresh();
            }
        }

        if (count($allocations) === 0 && $balanceAmount > 0.005) {
            $anchorPurchase = RawMaterialPurchase::where('supplier_id', $supplier->supplier_id)
                ->orderBy('purchase_date', 'desc')
                ->orderBy('purchase_id', 'desc')
                ->first();

            if ($anchorPurchase) {
                PurchasePaymentDocument::create([
                    'purchase_id'       => $anchorPurchase->purchase_id,
                    'document_number'   => $documentNumber,
                    'payment_group_id'  => $groupId,
                    'document_type'     => $p['payment_method'],
                    'check_id'          => $check ? $check->check_id : null,
                    'traite_id'         => $traiteId,
                    'file_path'         => $p['file_path'],
                    'original_filename' => $p['original_filename'],
                    'amount'            => 0,
                    'paid_amount'       => $balanceAmount,
                    'payment_method'    => $p['payment_method'],
                    'payment_date'      => $p['payment_date'],
                    'notes'             => $p['notes'] ?? ('Paiement fournisseur (solde) – ' . $supplier->display_name),
                    'uploaded_by'       => auth()->id(),
                ]);
            }
        }

        // Leftover with no unpaid purchase to absorb it (or an overpayment) is credited
        // directly to the supplier balance — covers old debit balances tracked before
        // any purchase existed in the app.
        if ($balanceAmount > 0.005) {
            $previousBalance = (float) $supplier->balance;
            $newBalance      = $previousBalance - $balanceAmount;
            $supplier->update(['balance' => $newBalance]);
            $supplier->balanceHistory()->create([
                'previous_balance' => $previousBalance,
                'new_balance'      => $newBalance,
                'amount'           => -$balanceAmount,
                'type'             => 'payment_added',
                'reference_type'   => 'direct',
                'reference_id'     => 0,
                'description'      => $p['notes'] ?: ('Paiement fournisseur (solde): ' . number_format($balanceAmount, 2, ',', '.') . ' DH'),
                'created_by'       => auth()->id(),
            ]);
            $supplier->refresh();
            $newSupplierBalance = $newBalance;
        }

        if ($check) {
            $check->remaining_amount = max(0, $check->remaining_amount - $requestedAmount);
            if ($check->remaining_amount <= 0) $check->status = 'allocated';
            $check->deposit_date  = $p['payment_date'];
            $check->clearing_date = $p['payment_date'];
            $check->save();
        }

        return [
            'group_id'          => $groupId,
            'document_number'   => $documentNumber,
            'allocations'       => $allocations,
            'total_distributed' => array_sum(array_column($allocations, 'amount')),
            'balance_amount'    => $balanceAmount,
            'new_balance'       => $newSupplierBalance,
        ];
    }

    /**
     * Undo every document of a payment. `$bounce` marks the check / traite as
     * bounced (deletion); an edit only releases them so they can be re-applied.
     *
     * Must run inside a transaction.
     */
    private function reversePaymentGroup($docs, Supplier $supplier, bool $bounce): void
    {
        $purchases = [];

        foreach ($docs as $doc) {
            $purchase = $doc->purchase;
            $amount   = (float) $doc->amount;
            $excess   = (float) $doc->excess_amount;

            if ($purchase) {
                $purchases[$purchase->purchase_id] = $purchase;
            }

            if ($doc->payment_method === 'check' && $purchase) {
                $allocation = CheckAllocation::where('purchase_id', $purchase->purchase_id)
                    ->where('allocated_amount', $doc->amount)
                    ->when($doc->check_id, fn($q) => $q->where('check_id', $doc->check_id))
                    ->first();

                if ($allocation) {
                    $check = $allocation->check;
                    if ($check) {
                        $check->remaining_amount += (float) $allocation->allocated_amount;
                        if ($bounce) {
                            $check->status = 'bounced';
                        } elseif ($check->status === 'allocated') {
                            $check->status = 'deposited';
                        }
                        $check->save();
                    }
                    $allocation->delete();
                }
            }

            if ($doc->payment_method === 'check' && $excess > 0.005 && $doc->check_id) {
                $check = Check::find($doc->check_id);
                if ($check) {
                    $check->remaining_amount += $excess;
                    if (!$bounce && $check->status === 'allocated') {
                        $check->status = 'deposited';
                    }
                    if ($bounce) {
                        $check->status = 'bounced';
                    }
                    $check->save();
                }
            }

            if ($bounce && $doc->payment_method === 'traite' && $doc->traite_id) {
                $traite = Traite::find($doc->traite_id);
                if ($traite) {
                    $traite->status = 'bounced';
                    $traite->save();
                }
            }

            // The file is shared by the whole payment; an edit keeps it.
            if ($bounce && $doc->file_path) {
                Storage::disk('public')->delete($doc->file_path);
            }

            $doc->delete();

            // Undoing the payment means the supplier is owed that amount again
            if ($amount > 0.005 && $purchase
                && $this->purchaseTracksBalance($supplier->supplier_id, $purchase->purchase_id)) {
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance + $amount;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => $amount,
                    'type'             => $bounce ? 'payment_deleted' : 'payment_updated',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => ($bounce ? 'Paiement supprimé' : 'Paiement modifié (annulation)')
                        . " sur achat #{$purchase->purchase_number}: +" . number_format($amount, 2, ',', '.') . ' DH',
                    'created_by'       => auth()->id(),
                ]);
                $supplier->refresh();
            }

            if ($excess > 0.005) {
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance + $excess;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => $excess,
                    'type'             => $bounce ? 'payment_deleted' : 'payment_updated',
                    'reference_type'   => $purchase ? 'purchase' : 'direct',
                    'reference_id'     => $purchase ? $purchase->purchase_id : 0,
                    'description'      => ($bounce ? 'Paiement supprimé' : 'Paiement modifié (annulation)')
                        . ' sur solde fournisseur: +' . number_format($excess, 2, ',', '.') . ' DH',
                    'created_by'       => auth()->id(),
                ]);
                $supplier->refresh();
            }
        }

        foreach ($purchases as $purchase) {
            $totalPaid = (float) $purchase->paymentDocuments()->sum('amount');
            $purchase->paid_amount    = $totalPaid;
            $purchase->payment_status = $totalPaid <= 0
                ? 'pending'
                : ($totalPaid >= (float) $purchase->final_amount - 0.01 ? 'paid' : 'partial');
            $purchase->save();
        }
    }

    /**
     * Undo every payment applied to a purchase that is being deleted.
     *
     * A payment covering this purchase alone is undone like a deleted payment —
     * the chèque / traite is bounced and the file removed. A payment spread over
     * several purchases keeps its chèque, traite and file for the purchases that
     * survive: only the slice of the deleted purchase is released.
     *
     * Must run inside a transaction.
     */
    private function reversePurchasePayments($docs, Supplier $supplier, $purchaseId): void
    {
        $groupIds = $docs->pluck('payment_group_id')->filter()->unique();

        $sharedGroups = $groupIds->isEmpty()
            ? collect()
            : PurchasePaymentDocument::whereIn('payment_group_id', $groupIds)
                ->where('purchase_id', '!=', $purchaseId)
                ->pluck('payment_group_id')
                ->unique();

        [$shared, $exclusive] = $docs->partition(
            fn($doc) => $doc->payment_group_id && $sharedGroups->contains($doc->payment_group_id)
        );

        if ($exclusive->isNotEmpty()) {
            $this->reversePaymentGroup($exclusive, $supplier, true);
            $supplier->refresh();
        }

        if ($shared->isNotEmpty()) {
            $this->reversePaymentGroup($shared, $supplier, false);
            $supplier->refresh();
        }
    }

    /** Purchases booked into the supplier balance are the only ones a payment may unwind. */
    private function purchaseTracksBalance($supplierId, $purchaseId): bool
    {
        return DB::table('supplier_balance_history')
            ->where('supplier_id', $supplierId)
            ->where('reference_id', $purchaseId)
            ->whereIn('type', ['purchase_unpaid', 'purchase_created'])
            ->exists();
    }

    private function distributionMessage(array $result): string
    {
        $message = [];

        if (count($result['allocations']) > 0) {
            $message[] = number_format($result['total_distributed'], 2, ',', '.')
                . ' DH distribués sur ' . count($result['allocations']) . ' achat(s)';
        }

        if ($result['balance_amount'] > 0.005) {
            $newBalance = $result['new_balance'];
            $message[] = number_format($result['balance_amount'], 2, ',', '.')
                . ' DH ajoutés au solde fournisseur (nouveau solde: '
                . number_format(abs($newBalance), 2, ',', '.') . ' DH '
                . ($newBalance > 0.01 ? 'dû' : ($newBalance < -0.01 ? 'crédit' : 'soldé')) . ')';
        }

        return implode(' + ', $message);
    }

    public function create()
    {
        $suppliers = Supplier::where('is_active', true)->get();
        $materials = RawMaterial::where('is_active', true)->get();
        $magazines = Magazine::where('is_active', true)->get();
        $purchaseNumber = 'ACH-' . date('Ymd') . '-' . str_pad(RawMaterialPurchase::count() + 1, 4, '0', STR_PAD_LEFT);

        return view('pages.raw-material-purchases.create', compact('suppliers', 'materials', 'magazines', 'purchaseNumber'));
    }

    /**
     * Validate raw item payloads coming from the create/edit forms and
     * normalize them to the exact set of columns stored on
     * raw_material_purchase_items, based on each row's item_type.
     */
    private function normalizeAndValidateItems(array $items): array
    {
        if (empty($items)) {
            throw new \Exception('Aucun article ajouté');
        }

        $normalized = [];
        foreach ($items as $index => $item) {
            $rowLabel = 'Article ' . ($index + 1);
            $itemType = $item['item_type'] ?? 'raw_material';

            if (!in_array($itemType, ['raw_material', 'charge_diverse'], true)) {
                throw new \Exception("$rowLabel: type d'article invalide");
            }

            if ($itemType === 'charge_diverse') {
                $description = trim((string) ($item['description'] ?? ''));
                if ($description === '') {
                    throw new \Exception("$rowLabel: veuillez saisir une description pour la charge diverse");
                }
                if (!isset($item['total_price']) || !is_numeric($item['total_price']) || (float) $item['total_price'] <= 0) {
                    throw new \Exception("$rowLabel: veuillez saisir un prix total valide pour la charge diverse");
                }

                $normalized[] = [
                    'item_type' => 'charge_diverse',
                    'material_id' => null,
                    'description' => $description,
                    'quantity' => null,
                    'unit_price' => null,
                    'total_price' => round((float) $item['total_price'], 2),
                ];
            } else {
                if (empty($item['material_id']) || !RawMaterial::where('material_id', $item['material_id'])->exists()) {
                    throw new \Exception("$rowLabel: veuillez sélectionner une matière première valide");
                }
                if (!isset($item['quantity']) || !is_numeric($item['quantity']) || (float) $item['quantity'] <= 0) {
                    throw new \Exception("$rowLabel: veuillez saisir une quantité valide");
                }
                if (!isset($item['unit_price']) || !is_numeric($item['unit_price']) || (float) $item['unit_price'] < 0) {
                    throw new \Exception("$rowLabel: veuillez saisir un prix unitaire valide");
                }

                $quantity = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];

                $normalized[] = [
                    'item_type' => 'raw_material',
                    'material_id' => $item['material_id'],
                    'description' => null,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'total_price' => round($quantity * $unitPrice, 2),
                ];
            }
        }

        return $normalized;
    }

    public function getPurchaseDetails($id)
    {
        $purchase = RawMaterialPurchase::findOrFail($id);
        return response()->json([
            'success' => true,
            'purchase_number' => $purchase->purchase_number,
            'final_amount' => $purchase->final_amount,
            'total_paid' => $purchase->total_paid,
            'remaining' => $purchase->final_amount - $purchase->total_paid
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'purchase_number' => 'required|unique:raw_material_purchases,purchase_number',
            'supplier_id' => 'required|exists:suppliers,supplier_id',
            'magazine_id' => 'required|exists:magazines,magazine_id',
            'purchase_date' => 'required|date',
            'expected_delivery_date' => 'nullable|date',
            'include_tva' => 'nullable|boolean',
            'discount_percentage' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string',
            'items' => 'required|json',
            'payment_documents' => 'nullable|json',
        ]);

        DB::beginTransaction();
        try {
            $items = json_decode($request->items, true);
            $items = $this->normalizeAndValidateItems($items ?? []);

            // Calculate totals
            $subtotal = 0;
            foreach ($items as $item) {
                $subtotal += $item['total_price'];
            }

            $discountPercentage = $request->discount_percentage ?? 0;
            $discountAmount = ($subtotal * $discountPercentage) / 100;
            $finalAmount = $subtotal - $discountAmount;
            $includeTva = $request->boolean('include_tva');

            // Create purchase
            $purchase = RawMaterialPurchase::create([
                'purchase_number' => $request->purchase_number,
                'supplier_id' => $request->supplier_id,
                'magazine_id' => $request->magazine_id,
                'purchase_date' => $request->purchase_date,
                'expected_delivery_date' => $request->expected_delivery_date,
                'total_amount' => $subtotal,
                'include_tva' => $includeTva,
                'discount_percentage' => $discountPercentage,
                'discount_amount' => $discountAmount,
                'final_amount' => $finalAmount,
                'payment_status' => 'pending',
                'notes' => $request->notes,
                'created_by' => auth()->id(),
            ]);

            // Create items
            foreach ($items as $item) {
                RawMaterialPurchaseItem::create(array_merge($item, [
                    'purchase_id' => $purchase->purchase_id,
                ]));
            }

            // Process payments if any
            $paymentDocs = json_decode($request->payment_documents, true) ?? [];
            $totalPaid = 0;
            $fileIndex = 0;

            foreach ($paymentDocs as $doc) {
                $amount = $doc['amount'];
                $totalPaid += $amount;

                // Handle file upload
                $filePath = null;
                $originalFilename = null;
                if ($request->hasFile('payment_file_' . $fileIndex)) {
                    $file = $request->file('payment_file_' . $fileIndex);
                    $originalFilename = $file->getClientOriginalName();
                    $filePath = $file->store('payment-documents/' . date('Y/m'), 'public');
                    $fileIndex++;
                }

                $docCheckId  = null;
                $docTraiteId = null;

                // Handle check allocation
                if ($doc['payment_method'] === 'check' && isset($doc['check_id'])) {
                    $check = Check::find($doc['check_id']);
                    if ($check) {
                        $docCheckId = $check->check_id;
                        CheckAllocation::create([
                            'check_id'         => $check->check_id,
                            'purchase_id'      => $purchase->purchase_id,
                            'allocated_amount' => $amount,
                            'notes'            => 'Paiement pour achat ' . $purchase->purchase_number,
                        ]);

                        // Mark check as fully encaissé
                        $check->remaining_amount = 0;
                        $check->status           = 'allocated';
                        $check->deposit_date     = $doc['payment_date'];
                        $check->clearing_date    = $doc['payment_date'];
                        $check->save();
                    }
                }

                // Create payment document with check/traite reference
                PurchasePaymentDocument::create([
                    'purchase_id'      => $purchase->purchase_id,
                    'document_number'  => PurchasePaymentDocument::generateDocumentNumber(),
                    'document_type'    => $doc['payment_method'],
                    'check_id'         => $docCheckId,
                    'traite_id'        => $docTraiteId,
                    'file_path'        => $filePath,
                    'original_filename' => $originalFilename,
                    'amount'           => $amount,
                    'payment_method'   => $doc['payment_method'],
                    'payment_date'     => $doc['payment_date'],
                    'notes'            => $doc['notes'] ?? null,
                    'uploaded_by'      => auth()->id(),
                ]);
            }

            // Update payment status
            $paymentStatus = 'pending';
            if ($totalPaid >= $finalAmount) {
                $paymentStatus = 'paid';
            } elseif ($totalPaid > 0) {
                $paymentStatus = 'partial';
            }

            $purchase->update([
                'paid_amount'    => $totalPaid,
                'payment_status' => $paymentStatus,
            ]);

            // Update supplier balance with unpaid/excess amount from this purchase
            $unpaidAmount = $finalAmount - $totalPaid;
            if (abs($unpaidAmount) > 0.005) {
                $supplier        = Supplier::findOrFail($request->supplier_id);
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance + $unpaidAmount;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => $unpaidAmount,
                    'type'             => $unpaidAmount > 0 ? 'purchase_unpaid' : 'overpayment_credit',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => $unpaidAmount > 0
                        ? "Achat #{$purchase->purchase_number}: " . number_format($unpaidAmount, 2) . " DH non payé"
                        : "Achat #{$purchase->purchase_number}: excédent " . number_format(abs($unpaidAmount), 2) . " DH crédité en solde",
                    'created_by'       => auth()->id(),
                ]);
            }

            DB::commit();

            return response()->json([
                'success'     => true,
                'message'     => 'Commande d\'achat créée avec succès!',
                'purchase_id' => $purchase->purchase_id
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function show($id)
    {
        $purchase = RawMaterialPurchase::with([
            'supplier',
            'creator',
            'items.rawMaterial',
            'magazine',
            'paymentDocuments.uploader',
            'checkAllocations.check'
        ])->findOrFail($id);

        return view('pages.raw-material-purchases.show', compact('purchase'));
    }

    public function edit($id)
    {
        $purchase = RawMaterialPurchase::with(['items.rawMaterial'])->findOrFail($id);

        $hasCheckAllocation = $purchase->checkAllocations()->exists();

        $suppliers = Supplier::where('is_active', true)->get();
        $materials = RawMaterial::where('is_active', true)->get();
        $magazines = Magazine::where('is_active', true)->get();

        return view('pages.raw-material-purchases.edit', compact('purchase', 'suppliers', 'materials', 'magazines', 'hasCheckAllocation'));
    }

    public function update(Request $request, $id)
    {
        $purchase = RawMaterialPurchase::findOrFail($id);

        if ($purchase->checkAllocations()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cette commande a déjà des allocations de chèques. Vous ne pouvez plus la modifier.'
            ], 400);
        }

        $request->validate([
            'supplier_id' => 'required|exists:suppliers,supplier_id',
            'magazine_id' => 'required|exists:magazines,magazine_id',
            'purchase_date' => 'required|date',
            'expected_delivery_date' => 'nullable|date',
            'include_tva' => 'nullable|boolean',
            'discount_percentage' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string',
            'items' => 'required|json',
        ]);

        DB::beginTransaction();
        try {
            $items = json_decode($request->items, true);
            $items = $this->normalizeAndValidateItems($items ?? []);

            // Calculate totals
            $subtotal = 0;
            foreach ($items as $item) {
                $subtotal += $item['total_price'];
            }

            $discountPercentage = $request->discount_percentage ?? 0;
            $discountAmount = ($subtotal * $discountPercentage) / 100;
            $finalAmount = $subtotal - $discountAmount;
            $includeTva = $request->boolean('include_tva');

            $oldFinalAmount = (float) $purchase->final_amount;
            $oldSupplierId  = $purchase->supplier_id;
            $paidAmount     = (float) $purchase->paid_amount;

            // Update purchase
            $purchase->update([
                'supplier_id' => $request->supplier_id,
                'magazine_id' => $request->magazine_id,
                'purchase_date' => $request->purchase_date,
                'expected_delivery_date' => $request->expected_delivery_date,
                'total_amount' => $subtotal,
                'include_tva' => $includeTva,
                'discount_percentage' => $discountPercentage,
                'discount_amount' => $discountAmount,
                'final_amount' => $finalAmount,
                'notes' => $request->notes,
            ]);

            // Delete existing items
            $purchase->items()->delete();

            // Create new items
            foreach ($items as $item) {
                RawMaterialPurchaseItem::create(array_merge($item, [
                    'purchase_id' => $purchase->purchase_id,
                ]));
            }

            // Sync supplier balance with the change in unpaid amount (final_amount - paid_amount)
            $oldRemaining = $oldFinalAmount - $paidAmount;
            $newRemaining = (float) $finalAmount - $paidAmount;

            if ($oldSupplierId == $request->supplier_id) {
                $delta = $newRemaining - $oldRemaining;
                if (abs($delta) > 0.005) {
                    $supplier        = $purchase->supplier;
                    $previousBalance = (float) $supplier->balance;
                    $newBalance      = $previousBalance + $delta;
                    $supplier->update(['balance' => $newBalance]);
                    $supplier->balanceHistory()->create([
                        'previous_balance' => $previousBalance,
                        'new_balance'      => $newBalance,
                        'amount'           => $delta,
                        'type'             => 'purchase_updated',
                        'reference_type'   => 'purchase',
                        'reference_id'     => $purchase->purchase_id,
                        'description'      => "Achat #{$purchase->purchase_number} modifié: " .
                            number_format($oldFinalAmount, 2, ',', '.') . ' → ' . number_format($finalAmount, 2, ',', '.') . ' DH',
                        'created_by'       => auth()->id(),
                    ]);
                }
            } else {
                // Supplier changed: move the unpaid debt from the old supplier to the new one
                if (abs($oldRemaining) > 0.005) {
                    $oldSupplier        = Supplier::find($oldSupplierId);
                    $oldPreviousBalance = (float) $oldSupplier->balance;
                    $oldNewBalance      = $oldPreviousBalance - $oldRemaining;
                    $oldSupplier->update(['balance' => $oldNewBalance]);
                    $oldSupplier->balanceHistory()->create([
                        'previous_balance' => $oldPreviousBalance,
                        'new_balance'      => $oldNewBalance,
                        'amount'           => -$oldRemaining,
                        'type'             => 'purchase_updated',
                        'reference_type'   => 'purchase',
                        'reference_id'     => $purchase->purchase_id,
                        'description'      => "Achat #{$purchase->purchase_number} transféré vers un autre fournisseur",
                        'created_by'       => auth()->id(),
                    ]);
                }
                if (abs($newRemaining) > 0.005) {
                    $newSupplier        = $purchase->supplier;
                    $newPreviousBalance = (float) $newSupplier->balance;
                    $newNewBalance      = $newPreviousBalance + $newRemaining;
                    $newSupplier->update(['balance' => $newNewBalance]);
                    $newSupplier->balanceHistory()->create([
                        'previous_balance' => $newPreviousBalance,
                        'new_balance'      => $newNewBalance,
                        'amount'           => $newRemaining,
                        'type'             => 'purchase_updated',
                        'reference_type'   => 'purchase',
                        'reference_id'     => $purchase->purchase_id,
                        'description'      => "Achat #{$purchase->purchase_number} repris depuis un autre fournisseur: " .
                            number_format($newRemaining, 2, ',', '.') . ' DH',
                        'created_by'       => auth()->id(),
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Commande d\'achat mise à jour avec succès!'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function destroy($id)
    {
        DB::beginTransaction();
        try {
            $purchase = RawMaterialPurchase::findOrFail($id);
            $isAdmin  = auth()->user() && auth()->user()->isAdmin();

            if ($purchase->actual_delivery_date && !$isAdmin) {
                return response()->json([
                    'success' => false,
                    'message' => 'Impossible de supprimer une commande déjà livrée.'
                ], 400);
            }

            // Admin override: a delivered order can be deleted, but the stock it
            // added on reception must come back out first. Refuse if any of it was
            // already consumed, to avoid pushing stock negative or corrupting FIFO cost history.
            if ($purchase->actual_delivery_date) {
                foreach ($purchase->items as $item) {
                    if ((float) $item->received_quantity <= 0) {
                        continue;
                    }

                    $movement = RawMaterialStockMovement::where('reference_type', 'purchase')
                        ->where('reference_id', $purchase->purchase_id)
                        ->where('material_id', $item->material_id)
                        ->with('details')
                        ->first();
                    $detail = $movement?->details->first();

                    if ($detail && (float) $detail->remaining_quantity < (float) $detail->quantity - 0.005) {
                        DB::rollBack();
                        $material = $item->rawMaterial;
                        return response()->json([
                            'success' => false,
                            'message' => 'Impossible de supprimer: le stock reçu pour ' .
                                ($material->material_name ?? 'cette matière') . ' a déjà été utilisé.'
                        ], 400);
                    }

                    $material = RawMaterial::find($item->material_id);
                    if (!$material) {
                        continue;
                    }

                    $oldStock = (float) $material->current_stock;
                    $newStock = $oldStock - (float) $item->received_quantity;

                    RawMaterialStockMovement::create([
                        'material_id'       => $item->material_id,
                        'movement_type'     => 'cancellation',
                        'quantity'          => $item->received_quantity,
                        'previous_stock'    => $oldStock,
                        'new_stock'         => $newStock,
                        'reference_type'    => 'purchase',
                        'reference_id'      => $purchase->purchase_id,
                        'reference_number'  => $purchase->purchase_number,
                        'movement_date'     => now(),
                        'performed_by'      => auth()->id(),
                        'notes'             => 'Annulation réception commande ' . $purchase->purchase_number,
                    ]);

                    if ($detail) {
                        $detail->delete();
                    }

                    $material->current_stock = $newStock;
                    $material->save();
                }
            }

            $supplier   = $purchase->supplier;
            $docs       = $purchase->paymentDocuments()->with('purchase')->orderBy('document_id')->get();
            $paidCount  = $docs->count();
            $paidAmount = (float) $docs->sum(fn($doc) => $doc->actual_amount);

            // A paid purchase can still be deleted: every payment it carries is undone
            // first (chèque / traite released, amount given back to the supplier
            // balance), then the purchase itself leaves the balance below.
            if ($supplier && $docs->isNotEmpty()) {
                $this->reversePurchasePayments($docs, $supplier, $purchase->purchase_id);
            }

            $purchase->refresh();
            $remainingAmount = (float) $purchase->final_amount - (float) $purchase->total_paid;
            if ($supplier && abs($remainingAmount) > 0.005 && $this->purchaseTracksBalance($supplier->supplier_id, $purchase->purchase_id)) {
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance - $remainingAmount;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => -$remainingAmount,
                    'type'             => 'purchase_deleted',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => "Achat #{$purchase->purchase_number} supprimé: " .
                        number_format($remainingAmount, 2, ',', '.') . ' DH retiré du solde fournisseur',
                    'created_by'       => auth()->id(),
                ]);
            }

            // Nothing may point at the purchase once it is gone: hand back whatever a
            // leftover allocation still holds on its chèque.
            foreach (CheckAllocation::where('purchase_id', $purchase->purchase_id)->get() as $allocation) {
                if ($check = $allocation->check) {
                    $check->remaining_amount += (float) $allocation->allocated_amount;
                    $check->save();
                }
                $allocation->delete();
            }

            $purchase->paymentDocuments()->delete();
            $purchase->items()->delete();
            $purchase->delete();

            DB::commit();

            $message = 'Commande d\'achat supprimée avec succès!';
            if ($paidCount > 0) {
                $message .= ' ' . $paidCount . ' paiement(s) de ' . number_format($paidAmount, 2, ',', '.')
                    . ' DH supprimé(s) et retiré(s) du solde fournisseur.';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function addPayment(Request $request)
    {
        $request->validate([
            'purchase_id'     => 'required|exists:raw_material_purchases,purchase_id',
            'amount'          => 'required|numeric|min:0.01',
            'payment_method'  => 'required|in:cash,bank_transfer,check,credit_card,traite',
            'payment_date'    => 'required|date',
            'notes'           => 'nullable|string',
            'check_id'        => 'required_if:payment_method,check|nullable|exists:checks,check_id',
            'payment_file'    => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
            'traite_id'       => 'nullable|exists:traites,traite_id',
            'traite_number'   => 'nullable|string|max:50',
            'traite_due_date' => 'nullable|date',
            'traite_bank'     => 'nullable|string|max:100',
        ]);

        DB::beginTransaction();
        try {
            $purchase = RawMaterialPurchase::findOrFail($request->purchase_id);
            $remaining = (float) $purchase->final_amount - (float) $purchase->total_paid;

            if ($remaining <= 0.005) {
                return response()->json(['success' => false, 'message' => 'Cet achat est déjà entièrement soldé.'], 400);
            }

            $requestedAmount  = (float) $request->amount;
            $allowOverpayment = in_array($request->payment_method, ['cash', 'bank_transfer', 'credit_card']);

            if (!$allowOverpayment && $requestedAmount > $remaining + 0.005) {
                return response()->json([
                    'success' => false,
                    'message' => 'Le montant dépasse le reste à payer (' . number_format($remaining, 2, ',', '.') . ' DH)'
                ], 400);
            }

            $paymentAmount = min($requestedAmount, $remaining);
            $excess        = max(0, $requestedAmount - $remaining);

            $filePath = null;
            $originalFilename = null;
            if ($request->hasFile('payment_file')) {
                $file = $request->file('payment_file');
                $originalFilename = $file->getClientOriginalName();
                $filePath = $file->store('payment-documents/' . date('Y/m'), 'public');
            }

            // Resolve check before creating the payment doc
            $check    = null;
            $checkId  = null;
            $traiteId = null;

            if ($request->payment_method === 'check') {
                $check = Check::find($request->check_id);
                if (!$check) {
                    throw new \Exception('Chèque non trouvé');
                }

                if (CheckAllocation::where('check_id', $check->check_id)->exists()) {
                    throw new \Exception('Ce chèque a déjà été utilisé');
                }

                $checkId = $check->check_id;
            }

            if ($request->payment_method === 'traite') {
                if ($request->traite_id) {
                    $traite = Traite::findOrFail($request->traite_id);
                    $traite->status       = 'paid';
                    $traite->payment_date = now();
                    $traite->save();
                    $traiteId = $traite->traite_id;
                } else {
                    $traiteNumber = $request->traite_number ?: ('TR-FOUR-' . date('Ymd') . '-' . str_pad(Traite::count() + 1, 4, '0', STR_PAD_LEFT));
                    $newTraite = Traite::create([
                        'traite_number' => $traiteNumber,
                        'order_id'      => null,
                        'client_id'     => null,
                        'amount'        => $request->amount,
                        'issue_date'    => $request->payment_date,
                        'due_date'      => $request->traite_due_date ?? $request->payment_date,
                        'bank_name'     => $request->traite_bank,
                        'notes'         => 'Traite fournisseur – achat #' . $purchase->purchase_number,
                        'status'        => 'paid',
                        'payment_date'  => now(),
                        'created_by'    => auth()->id(),
                    ]);
                    $traiteId = $newTraite->traite_id;
                }
            }

            PurchasePaymentDocument::create([
                'purchase_id'     => $purchase->purchase_id,
                'document_number' => PurchasePaymentDocument::generateDocumentNumber(),
                'document_type'   => $request->payment_method,
                'check_id'        => $checkId,
                'traite_id'       => $traiteId,
                'file_path'       => $filePath,
                'original_filename' => $originalFilename,
                'amount'          => $paymentAmount,
                'paid_amount'     => $requestedAmount,
                'payment_method'  => $request->payment_method,
                'payment_date'    => $request->payment_date,
                'notes'           => $request->notes,
                'uploaded_by'     => auth()->id(),
            ]);

            if ($check) {
                CheckAllocation::create([
                    'check_id'         => $check->check_id,
                    'purchase_id'      => $purchase->purchase_id,
                    'allocated_amount' => $paymentAmount,
                    'notes'            => $request->notes,
                ]);

                $check->remaining_amount = max(0, $check->remaining_amount - $paymentAmount);
                if ($check->remaining_amount <= 0) $check->status = 'allocated';
                $check->deposit_date  = $request->payment_date;
                $check->clearing_date = $request->payment_date;
                $check->save();
            }

            // total_paid accessor queries payment documents (new doc already inserted above)
            $newTotalPaid = (float) $purchase->total_paid;
            $paymentStatus = 'pending';
            if ($newTotalPaid >= $purchase->final_amount) {
                $paymentStatus = 'paid';
            } elseif ($newTotalPaid > 0) {
                $paymentStatus = 'partial';
            }

            $purchase->update([
                'paid_amount'    => $newTotalPaid,
                'payment_status' => $paymentStatus,
            ]);

            // Update supplier balance
            $supplier = Supplier::findOrFail($purchase->supplier_id);

            // Decrement balance by payment amount (only for purchases tracked in balance history)
            $isPurchaseTracked = DB::table('supplier_balance_history')
                ->where('supplier_id', $purchase->supplier_id)
                ->where('reference_id', $purchase->purchase_id)
                ->whereIn('type', ['purchase_unpaid', 'purchase_created'])
                ->exists();

            if ($isPurchaseTracked && $paymentAmount > 0.005) {
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance - $paymentAmount;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => -$paymentAmount,
                    'type'             => 'payment_added',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => "Paiement achat #{$purchase->purchase_number}: " . number_format($paymentAmount, 2) . " DH",
                    'created_by'       => auth()->id(),
                ]);
                $supplier->refresh();
            }

            // Credit overpayment excess to supplier balance
            if ($excess > 0.005) {
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance - $excess;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => -$excess,
                    'type'             => 'overpayment_credit',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => "Excédent paiement achat #{$purchase->purchase_number}: " . number_format($excess, 2) . " DH crédité en solde",
                    'created_by'       => auth()->id(),
                ]);
            }

            DB::commit();

            $message = 'Paiement ajouté avec succès!';
            if ($excess > 0.005) {
                $message .= ' Excédent de ' . number_format($excess, 2, ',', '.') . ' DH crédité en solde fournisseur.';
            }

            return response()->json([
                'success'        => true,
                'message'        => $message,
                'new_total_paid' => number_format($newTotalPaid, 2, ',', '.'),
                'remaining'      => number_format($purchase->final_amount - $newTotalPaid, 2, ',', '.'),
                'payment_status' => $paymentStatus,
                'excess_credited' => $excess > 0.005 ? number_format($excess, 2, ',', '.') : null,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getAvailableChecks(Request $request)
    {
        $type = $request->get('type');

        // Collect all used check IDs from both allocations and payment documents
        $usedViaAllocations = CheckAllocation::pluck('check_id');
        $usedViaDocs        = PurchasePaymentDocument::whereNotNull('check_id')->pluck('check_id');
        $usedCheckIds       = $usedViaAllocations->merge($usedViaDocs)->unique();

        $query = Check::where('is_active', true)
            ->whereIn('status', ['pending', 'deposited', 'cleared'])
            ->where('remaining_amount', '>', 0)
            ->whereNotIn('check_id', $usedCheckIds);

        if ($type) {
            $query->where('check_type', $type);
        }

        $checks = $query->get()
            ->filter(function ($check) {
                return $check->available_amount > 0;
            })
            ->map(function ($check) {
                return [
                    'check_id'        => $check->check_id,
                    'check_number'    => $check->check_number,
                    'check_type'      => $check->check_type,
                    'image_url'       => $check->check_image ? asset('storage/' . $check->check_image) : null,
                    'bank_name'       => $check->bank_name,
                    'amount'          => $check->amount,
                    'available_amount' => $check->available_amount,
                    'issue_date'      => $check->issue_date ? $check->issue_date->format('Y-m-d') : null,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => $checks
        ]);
    }

    public function getAvailableTraites()
    {
        $traites = Traite::where('status', 'pending')
            ->whereNull('order_id')
            ->orderBy('due_date', 'asc')
            ->get()
            ->map(function ($traite) {
                return [
                    'traite_id'     => $traite->traite_id,
                    'traite_number' => $traite->traite_number,
                    'bank_name'     => $traite->bank_name,
                    'amount'        => (float) $traite->amount,
                    'issue_date'    => $traite->issue_date ? $traite->issue_date->format('Y-m-d') : null,
                    'due_date'      => $traite->due_date ? $traite->due_date->format('Y-m-d') : null,
                    'document_url'  => $traite->document_path ? asset('storage/' . $traite->document_path) : null,
                ];
            })
            ->values();

        return response()->json(['success' => true, 'data' => $traites]);
    }

    public function storeTraite(Request $request)
    {
        $request->validate([
            'traite_number' => 'nullable|string|max:50',
            'bank_name' => 'nullable|string|max:100',
            'amount' => 'required|numeric|min:0.01',
            'issue_date' => 'required|date',
            'due_date' => 'required|date',
            'drawee' => 'nullable|string|max:255',
            'traite_document' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        DB::beginTransaction();
        try {
            $filePath = null;
            $originalFilename = null;
            if ($request->hasFile('traite_document')) {
                $file = $request->file('traite_document');
                $originalFilename = $file->getClientOriginalName();
                $filePath = $file->store('traites/' . date('Y/m'), 'public');
            }

            // Auto-generate traite number if not provided
            $traiteNumber = $request->traite_number;
            if (empty($traiteNumber)) {
                $traiteNumber = 'TR-FOUR-' . date('Ymd') . '-' . str_pad(Traite::count() + 1, 4, '0', STR_PAD_LEFT);
            }

            $traite = Traite::create([
                'traite_number' => $traiteNumber,
                'bank_name' => $request->bank_name,
                'amount' => $request->amount,
                'issue_date' => $request->issue_date,
                'due_date' => $request->due_date,
                'drawee' => $request->drawee,
                'document_path' => $filePath,
                'original_filename' => $originalFilename,
                'status' => 'pending',
                'created_by' => auth()->id(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Traite ajoutée avec succès',
                'traite_id' => $traite->traite_id,
                'traite_number' => $traite->traite_number,
                'amount' => $traite->amount,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function storeCheck(Request $request)
    {
        $request->validate([
            'check_type' => 'required|in:entreprise,client',
            'check_number' => 'required|string|unique:checks,check_number',
            'bank_name' => 'required|string',
            'amount' => 'required|numeric|min:0.01',
            'issue_date' => 'required|date',
            'due_date' => 'required|date',
            'payee' => 'nullable|string',
            'check_file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120',
        ]);

        DB::beginTransaction();
        try {
            $filePath = null;
            if ($request->hasFile('check_file')) {
                $file = $request->file('check_file');
                $filePath = $file->store('checks/' . date('Y/m'), 'public');
            }

            $check = Check::create([
                'check_number' => $request->check_number,
                'check_type' => $request->check_type,
                'bank_name' => $request->bank_name,
                'amount' => $request->amount,
                'remaining_amount' => $request->amount,
                'account_holder' => $request->payee ?? auth()->user()->name,
                'issue_date' => $request->issue_date,
                'deposit_date' => $request->issue_date,
                'clearing_date' => $request->due_date,
                'check_image' => $filePath,
                'status' => 'pending',
                'is_active' => true,
                'created_by' => auth()->id(),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Chèque ajouté avec succès',
                'check_id' => $check->check_id,
                'check_number' => $check->check_number,
                'amount' => $check->amount,
                'available_amount' => $check->remaining_amount,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function showReceiptForm($id)
    {
        $purchase = RawMaterialPurchase::with(['items.rawMaterial', 'supplier', 'magazine'])->findOrFail($id);
        return view('pages.raw-material-purchases.receipt', compact('purchase'));
    }

    public function processReceipt(Request $request, $id)
    {
        $request->validate([
            'actual_delivery_date' => 'required|date',
            'items' => 'required|array',
            'items.*.purchase_item_id' => 'required|exists:raw_material_purchase_items,purchase_item_id',
            'items.*.received_quantity' => 'required|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $purchase = RawMaterialPurchase::findOrFail($id);

            if ($purchase->actual_delivery_date) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cette commande a déjà été livrée.'
                ], 400);
            }

            foreach ($request->items as $itemData) {
                $item = RawMaterialPurchaseItem::find($itemData['purchase_item_id']);
                if ($item && $itemData['received_quantity'] > $item->quantity) {
                    return response()->json([
                        'success' => false,
                        'message' => "La quantité reçue pour {$item->rawMaterial->material_name} ne peut pas dépasser la quantité commandée."
                    ], 400);
                }
            }

            $purchase->update(['actual_delivery_date' => $request->actual_delivery_date]);

            foreach ($request->items as $itemData) {
                $item = RawMaterialPurchaseItem::find($itemData['purchase_item_id']);
                if ($item && $itemData['received_quantity'] > 0) {
                    $item->received_quantity = $itemData['received_quantity'];
                    $item->save();

                    $material = RawMaterial::find($item->material_id);
                    if ($material) {
                        $oldStock = $material->current_stock;
                        $newStock = $oldStock + $itemData['received_quantity'];

                        $stockMovement = RawMaterialStockMovement::create([
                            'material_id' => $item->material_id,
                            'movement_type' => 'purchase',
                            'quantity' => $itemData['received_quantity'],
                            'previous_stock' => $oldStock,
                            'new_stock' => $newStock,
                            'reference_type' => 'purchase',
                            'reference_id' => $purchase->purchase_id,
                            'reference_number' => $purchase->purchase_number,
                            'movement_date' => now(),
                            'performed_by' => auth()->id(),
                            'notes' => 'Réception commande ' . $purchase->purchase_number,
                        ]);

                        StockMovementDetail::create([
                            'stock_movement_id' => $stockMovement->movement_id,
                            'material_id' => $item->material_id,
                            'quantity' => $itemData['received_quantity'],
                            'unit_price' => $item->unit_price,
                            'total_price' => $itemData['received_quantity'] * $item->unit_price,
                            'remaining_quantity' => $itemData['received_quantity'],
                        ]);

                        $material->current_stock = $newStock;
                        $material->save();
                    }
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Réception enregistrée avec succès!'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updatePaymentDocument(Request $request, $documentId)
    {
        $request->validate([
            'amount'          => 'required|numeric|min:0.01',
            'payment_date'    => 'required|date',
            'payment_method'  => 'required|in:cash,check,bank_transfer,traite,transfer,credit_card',
            'notes'           => 'nullable|string|max:1000',
            'document'        => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'check_id'        => 'nullable|exists:checks,check_id',
            'traite_id'       => 'nullable|exists:traites,traite_id',
            'traite_number'   => 'nullable|string|max:50',
            'traite_due_date' => 'nullable|date',
            'traite_bank'     => 'nullable|string|max:100',
        ]);

        // A slice of a distributed payment is not a payment of its own
        $grouped = PurchasePaymentDocument::findOrFail($documentId);
        if ($grouped->payment_group_id) {
            return response()->json([
                'success'          => false,
                'message'          => 'Ce paiement couvre plusieurs achats — modifiez-le en entier.',
                'payment_group_id' => $grouped->payment_group_id,
            ], 409);
        }

        DB::beginTransaction();
        try {
            $doc = PurchasePaymentDocument::findOrFail($documentId);
            $purchase = $doc->purchase;
            $oldAmount = $doc->amount;
            $oldMethod = $doc->payment_method;
            // Overpayment already credited to the balance by a previous save
            $oldExcess = $doc->excess_amount;

            // Check payments may only be corrected to cash
            if ($oldMethod === 'check' && !in_array($request->payment_method, ['check', 'cash'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Un paiement par chèque ne peut être modifié qu\'en espèces.',
                ], 400);
            }

            // The document may absorb at most what the other documents leave unpaid.
            // Beyond that it is an overpayment, credited to the supplier balance
            // (only for the methods that carry no external document to reconcile).
            $otherPaid  = $purchase->paymentDocuments()
                ->where('document_id', '!=', $doc->document_id)
                ->sum('amount');
            $maxAllowed = max(0, (float) $purchase->final_amount - (float) $otherPaid);

            $requestedAmount  = (float) $request->amount;
            $allowOverpayment = in_array($request->payment_method, ['cash', 'bank_transfer', 'credit_card']);

            if (!$allowOverpayment && $requestedAmount > $maxAllowed + 0.005) {
                return response()->json([
                    'success' => false,
                    'message' => 'Montant trop élevé. Maximum: ' . number_format($maxAllowed, 2, ',', '.') . ' DH'
                ], 400);
            }

            if ($maxAllowed < 0.01) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cet achat est déjà soldé par les autres paiements. Utilisez « Ajouter du solde » pour créditer le fournisseur.'
                ], 400);
            }

            $docAmount = min($requestedAmount, $maxAllowed);
            $excess    = max(0, $requestedAmount - $docAmount);

            // Handle file upload (replaces existing)
            $filePath = $doc->file_path;
            $originalFilename = $doc->original_filename;
            if ($request->hasFile('document')) {
                if ($filePath) Storage::disk('public')->delete($filePath);
                $file = $request->file('document');
                $originalFilename = $file->getClientOriginalName();
                $filename = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $filePath = $file->storeAs('payment-documents/' . date('Y/m'), $filename, 'public');
            }

            // If changing method away from check, release check allocation
            if ($oldMethod === 'check' && $request->payment_method !== 'check') {
                $allocation = CheckAllocation::where('purchase_id', $purchase->purchase_id)
                    ->where('allocated_amount', $oldAmount)
                    ->first();
                if ($allocation) {
                    $check = $allocation->check;
                    $check->remaining_amount += $allocation->allocated_amount;
                    if ($check->status === 'allocated') $check->status = 'deposited';
                    $check->save();
                    $allocation->delete();
                }
            }

            // If switching TO check, create new allocation
            if ($request->payment_method === 'check' && $oldMethod !== 'check') {
                $check = Check::findOrFail($request->check_id);
                CheckAllocation::create([
                    'check_id'         => $check->check_id,
                    'purchase_id'      => $purchase->purchase_id,
                    'allocated_amount' => $docAmount,
                    'notes'            => $request->notes ?? 'Modification paiement',
                ]);
                $check->remaining_amount = $check->amount - $check->allocations()->sum('allocated_amount');
                if ($check->remaining_amount <= 0) $check->status = 'allocated';
                $check->clearing_date = now();
                $check->save();
            }

            // If switching TO traite, create/use traite record
            if ($request->payment_method === 'traite' && $oldMethod !== 'traite') {
                if ($request->traite_id) {
                    Traite::findOrFail($request->traite_id)->update(['status' => 'paid', 'payment_date' => now()]);
                } else {
                    $traiteNumber = $request->traite_number ?: ('TR-FOUR-' . date('Ymd') . '-' . str_pad(Traite::count() + 1, 4, '0', STR_PAD_LEFT));
                    Traite::create([
                        'traite_number' => $traiteNumber,
                        'order_id'      => null,
                        'client_id'     => null,
                        'amount'        => $docAmount,
                        'issue_date'    => $request->payment_date,
                        'due_date'      => $request->traite_due_date ?? $request->payment_date,
                        'bank_name'     => $request->traite_bank,
                        'notes'         => 'Traite fournisseur – achat #' . $purchase->purchase_number . ' (modification)',
                        'status'        => 'paid',
                        'payment_date'  => now(),
                        'created_by'    => auth()->id(),
                    ]);
                }
            }

            $doc->update([
                'payment_method' => $request->payment_method,
                'document_type' => $request->payment_method,
                'amount' => $docAmount,
                'paid_amount' => $requestedAmount,
                'payment_date' => $request->payment_date,
                'notes' => $request->notes,
                'file_path' => $filePath,
                'original_filename' => $originalFilename,
            ]);

            // Recalculate purchase paid_amount
            $totalPaid = $purchase->paymentDocuments()->sum('amount');
            $purchase->paid_amount = $totalPaid;
            if ($totalPaid <= 0) {
                $purchase->payment_status = 'pending';
            } elseif ($totalPaid >= $purchase->final_amount - 0.01) {
                $purchase->payment_status = 'paid';
            } else {
                $purchase->payment_status = 'partial';
            }
            $purchase->save();

            // Sync supplier balance with the change in amount (only for payments that were tracked when added)
            $amountDelta = (float) $docAmount - (float) $oldAmount;
            if (abs($amountDelta) > 0.005) {
                $isPaymentTracked = DB::table('supplier_balance_history')
                    ->where('reference_id', $purchase->purchase_id)
                    ->where('type', 'payment_added')
                    ->exists();

                if ($isPaymentTracked) {
                    $supplier        = $purchase->supplier;
                    $previousBalance = (float) $supplier->balance;
                    $newBalance      = $previousBalance - $amountDelta;
                    $supplier->update(['balance' => $newBalance]);
                    $supplier->balanceHistory()->create([
                        'previous_balance' => $previousBalance,
                        'new_balance'      => $newBalance,
                        'amount'           => -$amountDelta,
                        'type'             => 'payment_updated',
                        'reference_type'   => 'purchase',
                        'reference_id'     => $purchase->purchase_id,
                        'description'      => "Paiement modifié sur achat #{$purchase->purchase_number}: " .
                            number_format($oldAmount, 2, ',', '.') . ' → ' . number_format($docAmount, 2, ',', '.') . ' DH',
                        'created_by'       => auth()->id(),
                    ]);
                }
            }

            // Credit only the change in overpayment, so re-saving the same
            // document never credits the excess twice
            $excessDelta = $excess - $oldExcess;
            if (abs($excessDelta) > 0.005) {
                $supplier        = $purchase->supplier()->first();
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance - $excessDelta;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => -$excessDelta,
                    'type'             => 'overpayment_credit',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => $excessDelta > 0
                        ? "Excédent paiement achat #{$purchase->purchase_number}: " . number_format($excessDelta, 2) . " DH crédité en solde"
                        : "Excédent paiement achat #{$purchase->purchase_number} réduit: " . number_format(abs($excessDelta), 2) . " DH repris du solde",
                    'created_by'       => auth()->id(),
                ]);
            }

            DB::commit();

            $message = 'Document de paiement mis à jour avec succès.';
            if ($excessDelta > 0.005) {
                $message .= ' Excédent de ' . number_format($excessDelta, 2, ',', '.') . ' DH crédité en solde fournisseur.';
            } elseif ($excessDelta < -0.005) {
                $message .= ' ' . number_format(abs($excessDelta), 2, ',', '.') . ' DH repris du solde fournisseur.';
            }

            return response()->json([
                'success'         => true,
                'message'         => $message,
                'excess_credited' => $excessDelta > 0.005 ? number_format($excessDelta, 2, ',', '.') : null,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function deletePaymentDocument($documentId)
    {
        // Deleting one slice would leave the rest of the payment dangling
        $grouped = PurchasePaymentDocument::findOrFail($documentId);
        if ($grouped->payment_group_id) {
            return $this->deletePaymentGroup($grouped->payment_group_id);
        }

        DB::beginTransaction();
        try {
            $doc = PurchasePaymentDocument::findOrFail($documentId);
            $purchase = $doc->purchase;
            $deletedAmount = (float) $doc->amount;
            $deletedExcess = (float) $doc->excess_amount;

            // Mark check/traite as bounced on deletion
            if ($doc->payment_method === 'check') {
                $allocation = CheckAllocation::where('purchase_id', $purchase->purchase_id)
                    ->where('allocated_amount', $doc->amount)
                    ->first();
                if ($allocation) {
                    $check = $allocation->check;
                    $check->status = 'bounced';
                    $check->save();
                    $allocation->delete();
                }
            }

            if ($doc->payment_method === 'traite' && $doc->traite_id) {
                $traite = Traite::find($doc->traite_id);
                if ($traite) {
                    $traite->status = 'bounced';
                    $traite->save();
                }
            }

            // Delete file
            if ($doc->file_path) {
                Storage::disk('public')->delete($doc->file_path);
            }

            $doc->delete();

            // Recalculate purchase paid_amount
            $totalPaid = $purchase->paymentDocuments()->sum('amount');
            $purchase->paid_amount = $totalPaid;
            if ($totalPaid <= 0) {
                $purchase->payment_status = 'pending';
            } elseif ($totalPaid >= $purchase->final_amount - 0.01) {
                $purchase->payment_status = 'paid';
            } else {
                $purchase->payment_status = 'partial';
            }
            $purchase->save();

            // Removing the payment means the supplier is owed that amount again (tracked payments only)
            if ($deletedAmount > 0.005) {
                $isPaymentTracked = DB::table('supplier_balance_history')
                    ->where('reference_id', $purchase->purchase_id)
                    ->where('type', 'payment_added')
                    ->exists();

                if ($isPaymentTracked) {
                    $supplier        = $purchase->supplier;
                    $previousBalance = (float) $supplier->balance;
                    $newBalance      = $previousBalance + $deletedAmount;
                    $supplier->update(['balance' => $newBalance]);
                    $supplier->balanceHistory()->create([
                        'previous_balance' => $previousBalance,
                        'new_balance'      => $newBalance,
                        'amount'           => $deletedAmount,
                        'type'             => 'payment_deleted',
                        'reference_type'   => 'purchase',
                        'reference_id'     => $purchase->purchase_id,
                        'description'      => "Paiement supprimé sur achat #{$purchase->purchase_number}: +" .
                            number_format($deletedAmount, 2, ',', '.') . ' DH',
                        'created_by'       => auth()->id(),
                    ]);
                }
            }

            if ($deletedExcess > 0.005) {
                $supplier        = $purchase->supplier;
                $previousBalance = (float) $supplier->balance;
                $newBalance      = $previousBalance + $deletedExcess;
                $supplier->update(['balance' => $newBalance]);
                $supplier->balanceHistory()->create([
                    'previous_balance' => $previousBalance,
                    'new_balance'      => $newBalance,
                    'amount'           => $deletedExcess,
                    'type'             => 'payment_deleted',
                    'reference_type'   => 'purchase',
                    'reference_id'     => $purchase->purchase_id,
                    'description'      => "Excédent paiement supprimé sur achat #{$purchase->purchase_number}: +" .
                        number_format($deletedExcess, 2, ',', '.') . ' DH repris du solde',
                    'created_by'       => auth()->id(),
                ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Document de paiement supprimé avec succès.',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Erreur: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function generatePdf($id)
    {
        $purchase = RawMaterialPurchase::with(['supplier', 'items.rawMaterial'])->findOrFail($id);
        // Implement PDF generation here
        return response()->json([
            'success' => true,
            'message' => 'PDF généré avec succès'
        ]);
    }
}
