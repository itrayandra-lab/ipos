<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Customer;
use App\Models\StoreSetting;
use App\Services\InvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Yajra\DataTables\Facades\DataTables;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\TransactionPayment;

class SalesDocumentController extends Controller
{
    private function requireInvoiceAccess(): void
    {
        $u = auth()->user();
        if (!$u->hasPermission('access_sales_invoices') && !$u->hasPermission('access_sales_pusat')) {
            abort(403, 'Anda tidak memiliki akses ke Invoice Penjualan.');
        }
    }

    public function invoices()
    {
        if (!auth()->user()->hasPermission('access_sales_invoices') && !auth()->user()->hasPermission('access_sales_pusat')) {
            abort(403, 'Anda tidak memiliki akses ke Invoice Penjualan.');
        }
        return view('admin.sales.invoice.index')->with('sb', 'SalesInvoices');
    }

    public function getInvoices(Request $request)
    {
        if ($request->ajax()) {
            $query = Transaction::with(['user', 'customer', 'payments', 'warehouse', 'items.product.merek', 'items.variant.netto'])
                ->whereNotNull('invoice_number');

            if ($request->has('payment_status') && !empty($request->payment_status)) {
                $query->where('payment_status', $request->payment_status);
            }

            if ($request->has('start_date') && !empty($request->start_date)) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }

            if ($request->has('end_date') && !empty($request->end_date)) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }

            $data = $query->latest();

            return DataTables::of($data)
                ->addIndexColumn()
                ->addColumn('invoice_info', function ($row) {
                    $invNum = $row->invoice_number;
                    $date = Carbon::parse($row->created_at)->format('d/m/Y');
                    $customer = $row->customer ? $row->customer->name : ($row->customer_name ?? '-');
                    return '<div>
                        <div class="font-weight-700 text-primary">' . $invNum . '</div>
                        <div class="text-muted small">' . $date . '</div>
                        <div class="font-weight-600">' . $customer . '</div>
                    </div>';
                })
                ->addColumn('produk', function ($row) {
                    $items = $row->items;
                    $html = '<div style="line-height: 1.8">';
                    foreach ($items as $item) {
                        if ($item->product) {
                            $merek = $item->product->merek ? $item->product->merek->name . ' ' : '';
                            $productName = $merek . $item->product->name;
                            $netto = '';
                            if ($item->variant && $item->variant->netto) {
                                $nettoValue = trim($item->variant->netto->netto_value ?? '');
                                $satuan = trim($item->variant->netto->satuan ?? '');
                                if ($nettoValue) {
                                    $netto = ' <span class="text-muted">' . $nettoValue . ' ' . $satuan . '</span>';
                                }
                            }
                            $html .= '<div><span class="text-muted">' . e($productName) . '</span>' . $netto . '</div>';
                        }
                    }
                    $html .= '</div>';
                    return $html;
                })
                ->addColumn('payment_info', function ($row) {
                    $total = 'Rp ' . number_format($row->total_amount, 0, ',', '.');
                    $totalPaid = $row->payments()->sum('amount');
                    $labels = [
                        'paid'     => '<span class="badge-soft badge-soft-success">Lunas</span>',
                        'unpaid'   => '<span class="badge-soft badge-soft-danger">Belum Bayar</span>',
                        'credit'   => $totalPaid > 0 
                                         ? '<span class="badge-soft badge-soft-info">DP Terbayar</span>' 
                                         : '<span class="badge-soft badge-soft-warning">Menunggu DP</span>',
                        'pending'  => '<span class="badge-soft badge-soft-warning">Pending</span>',
                        'draft'    => '<span class="badge-soft badge-soft-secondary">Draft</span>',
                        'canceled' => '<span class="badge-soft badge-soft-danger">Batal</span>',
                    ];
                    $statusBadge = $labels[$row->payment_status] ?? '<span class="badge-soft badge-soft-secondary">'.strtoupper($row->payment_status).'</span>';
                    return '<div>
                        <div class="amount-text">' . $total . '</div>
                        <div class="mt-1">' . $statusBadge . '</div>
                    </div>';
                })
                ->addColumn('warehouse_name', fn($row) => $row->warehouse?->name ?? 'Beautylatory')
                ->addColumn('action', function ($row) {
                    $isFinance = auth()->user()->isFinance();
                    $editBtn = !$isFinance ? '<a class="dropdown-item has-icon" href="' . route('admin.sales.invoices.edit', $row->id) . '"><i class="fas fa-edit text-warning"></i> Edit</a>' : '';
                    $deleteBtn = !$isFinance ? '
                            <div class="dropdown-divider"></div>
                            <a class="dropdown-item has-icon text-danger" href="javascript:void(0)" onclick="deleteInvoice(' . $row->id . ')"><i class="fas fa-trash"></i> Hapus</a>' : '';

                    return '
                    <div class="dropdown d-inline dropleft">
                        <button type="button" class="btn btn-action-custom btn-sm dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                            Action
                        </button>
                        <div class="dropdown-menu">
                            <a class="dropdown-item has-icon" href="' . route('admin.sales.invoices.show', $row->id) . '"><i class="fas fa-eye text-info"></i> Detail</a>
                            ' . $editBtn . '
                            <a class="dropdown-item has-icon" href="' . route('admin.sales.invoices.print', $row->id) . '" target="_blank"><i class="fas fa-print text-primary"></i> Cetak</a>
                            ' . $deleteBtn . '
                        </div>
                    </div>';
                })
                ->rawColumns(['invoice_info', 'produk', 'payment_info', 'warehouse_name', 'action'])
                ->make(true);
        }
    }

    public function createInvoice()
    {
        $customers = Customer::orderBy('name')->get();
        $bankAccounts = \App\Models\BankAccount::where('is_active', true)->orderBy('bank_name')->get();
        
        $batches = ProductBatch::with(['product.merek', 'variant.netto'])
            ->withSisa()
            ->where('qty', '>', 0)
            ->whereHas('product', fn($q) => $q->where('status', 'Y'))
            ->get()
            ->sortBy(fn($batch) => ($batch->product->merek->name ?? '') . ' ' . ($batch->product->name ?? ''));

        $batchList = [];
        foreach ($batches as $batch) {
            $product     = $batch->product;
            $variant     = $batch->variant;
            $netto       = $variant ? $variant->netto : null;
            
            $merekName   = ($product && $product->merek) ? trim($product->merek->name) : '';
            $productName = trim($product->name ?? '');
            $nettoValue  = $netto ? trim($netto->netto_value ?? '') : '';
            $satuan      = $netto ? trim($netto->satuan ?? '') : '';
            $batchNo     = trim($batch->batch_no ?? '');
            
            // Format: Merek + Produk + Netto + Satuan + (batch)
            $parts = array_filter([$merekName, $productName, $nettoValue, $satuan]);
            $labelText = implode(' ', $parts);
            $fullText = $labelText . ' (Stok: ' . $batch->current_stock . ')';
            
            $batchList[] = [
                'id'        => $batch->id,
                'text'      => $fullText,
                'price'     => $batch->variant ? $batch->variant->getSellingPrice() : ($product->price_real > 0 ? $product->price_real : $product->price),
                'stock'     => $batch->current_stock,
                'buy_price' => $batch->buy_price ?? 0,
            ];
        }

        // Add bundles to batchList
        $bundles = Product::where('is_bundle', true)->where('status', 'Y')->with('merek')->get();
        foreach ($bundles as $bundle) {
            $merekName = $bundle->merek ? trim($bundle->merek->name) : '';
            $labelText = implode(' ', array_filter([$merekName, trim($bundle->name)]));
            
            $batchList[] = [
                'id'        => 'bundle-' . $bundle->id,
                'text'      => $labelText . ' (Bundling)',
                'price'     => $bundle->price > 0 ? $bundle->price : ($bundle->variants->first()->price ?? 0),
                'stock'     => 999,
                'buy_price' => 0,
            ];
        }

        $nextInvoiceNumber = InvoiceService::generate();
        return view('admin.sales.invoice.create', compact('customers', 'batchList', 'nextInvoiceNumber', 'bankAccounts'))
            ->with('sb', 'SalesInvoices');
    }

    public function storeInvoice(Request $request)
    {
        $this->requireInvoiceAccess();
        $request->validate([
            'invoice_number' => ['nullable', 'string', 'max:50', 'regex:' . InvoiceService::PATTERN, 'unique:transactions,invoice_number'],
            'customer_id' => 'nullable|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'transaction_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'payment_method' => 'required|string|max:50',
            'payment_status' => 'required|in:draft,unpaid,paid,canceled,credit',
            'transaction_type' => 'required|in:produk,kelas',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_batch_id' => 'required|string',
            'items.*.qty' => 'required|integer|min:1',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'down_payment_amount' => 'nullable|numeric|min:0',
            'other_fees' => 'nullable|json',
        ]);

        try {
            $transaction = DB::transaction(function () use ($request) {
                $totalAmount   = 0;
                $itemsToCreate = [];
                $allocWarehouseId = \App\Models\Warehouse::where('type', 'main')->value('id');
                $allocService = new \App\Services\StockService();
                foreach ($request->items as $item) {
                    $isBundle = str_starts_with($item['product_batch_id'], 'bundle-');
                    $qty      = (int) $item['qty'];
                    $price    = (float) $item['price'];
                    $discount = (float) ($item['discount'] ?? 0);

                    if ($isBundle) {
                        $bundleId = str_replace('bundle-', '', $item['product_batch_id']);
                        $product = Product::findOrFail($bundleId);
                        $subtotal = ($price - $discount) * $qty;
                        $totalAmount += $subtotal;
                        $itemsToCreate[] = [
                            'product_id'       => $product->id,
                            'product_variant_id' => null,
                            'product_batch_id' => null,
                            'buy_price'        => 0,
                            'qty'              => $qty,
                            'price'            => $price,
                            'discount'         => $discount,
                            'subtotal'         => $subtotal,
                            'is_bundle_main'   => $isBundle // Temporary flag for logic
                        ];
                    } else {
                        $batch    = ProductBatch::with('product')->findOrFail($item['product_batch_id']);
                        $product  = $batch->product;

                        if (in_array($request->payment_status, ['paid', 'credit'])) {
                            // Alokasi otomatis lintas ID batch menggunakan FIFO. Mis. jual 50:
                            // 40 dari lapisan penerimaan tertua + 10 dari lapisan berikutnya.
                            // Model Jurnal: M tidak dikurangi; keluar tercatat via TI (masuk K).
                            // Diskon baris dibebankan ke slice pertama agar total tetap.
                            $slices = $allocService->allocateAcrossBatches(
                                $product->id,
                                $batch->product_variant_id,
                                $allocWarehouseId,
                                $qty
                            );
                            $totalAmount += $price * $qty - $discount;
                            $first = true;
                            foreach ($slices as $slice) {
                                $sliceDiscount = $first ? $discount : 0;
                                $first = false;
                                $itemsToCreate[] = [
                                    'product_id'       => $product->id,
                                    'product_variant_id' => $batch->product_variant_id,
                                    'product_batch_id' => $slice['batch']->id,
                                    'buy_price'        => $slice['batch']->buy_price ?? 0,
                                    'qty'              => $slice['take'],
                                    'price'            => $price,
                                    'discount'         => $sliceDiscount,
                                    'subtotal'         => ($price * $slice['take']) - $sliceDiscount,
                                    'is_bundle_main'   => false
                                ];
                            }
                        } else {
                            $subtotal = ($price - $discount) * $qty;
                            $totalAmount += $subtotal;
                            $itemsToCreate[] = [
                                'product_id'       => $product->id,
                                'product_variant_id' => $batch->product_variant_id,
                                'product_batch_id' => $batch->id,
                                'buy_price'        => $batch->buy_price ?? 0,
                                'qty'              => $qty,
                                'price'            => $price,
                                'discount'         => $discount,
                                'subtotal'         => $subtotal,
                                'is_bundle_main'   => $isBundle // Temporary flag for logic
                            ];
                        }
                    }
                }
                $otherFees = [];
                $otherFeesTotal = 0;
                if ($request->other_fees) {
                    $otherFees = json_decode($request->other_fees, true) ?? [];
                    foreach ($otherFees as $fee) {
                        $otherFeesTotal += (float)($fee['amount'] ?? 0);
                    }
                }
                $discountVal  = (float) ($request->discount ?? 0);
                $taxType      = $request->tax_type ?? 'none';
                $discountType = $request->discount_type ?? 'fixed';
                // PPN dihitung setelah diskon
                if ($taxType === 'ppn') {
                    $taxAmount = max(0, $totalAmount - $discountVal) * 0.11;
                } else {
                    $taxAmount = 0;
                }
                $grandTotal   = ($totalAmount - $discountVal) + $taxAmount + $otherFeesTotal;
                $txDate = $request->transaction_date ? Carbon::parse($request->transaction_date) : Carbon::now();
                $mainWarehouseId = \App\Models\Warehouse::where('type', 'main')->value('id');
                $transaction = Transaction::create([
                    'transaction_code' => \App\Services\TransactionCodeService::generate($txDate),
                    'user_id'          => auth()->id(),
                    'customer_id'      => $request->customer_id,
                    'customer_name'    => $request->customer_name,
                    'customer_phone'   => $request->customer_phone,
                    'customer_address' => $request->customer_address,
                    'bank_account_id'  => $request->bank_account_id,
                    'warehouse_id'     => $mainWarehouseId,
                    'source'           => 'offline-store',
                    'transaction_type' => $request->transaction_type,
                    'is_dp'            => $request->payment_status === 'credit',
                    'down_payment'     => $request->down_payment_amount ?? 0,
                    'notes'            => $request->notes,
                    'other_fees'       => $otherFees,
                    'total_amount'     => $grandTotal,
                    'discount'         => $discountVal,
                    'discount_type'    => $discountType,
                    'tax_type'         => $taxType,
                    'tax_amount'       => $taxAmount,
                    'payment_status'   => $request->payment_status,
                    'payment_method'   => $request->payment_method,
                    'delivery_type'    => 'pickup',
                    'created_at'       => $txDate,
                    'due_date'         => $request->due_date,
                ]);
                $invNum = $request->invoice_number ?: InvoiceService::generate($txDate);
                $transaction->update(['invoice_number' => $invNum]);

                // DP dicatat sebagai pembayaran nyata agar sisa tagihan benar
                $dpAmount = (float) ($request->down_payment_amount ?? 0);
                if ($request->payment_status === 'credit' && $dpAmount > 0) {
                    if ($dpAmount > $grandTotal + 0.01) {
                        throw new \Exception('Down payment melebihi total invoice.');
                    }
                    $transaction->ensureDownPaymentRecorded();
                }
                $stockService = new \App\Services\StockService();
                $syncInvoiceProductIds = [];
                foreach ($itemsToCreate as $itemData) {
                    $isBundleMain = $itemData['is_bundle_main'] ?? false;
                    unset($itemData['is_bundle_main']);

                    $itemData['transaction_id'] = $transaction->id;
                    $mainItem = TransactionItem::create($itemData);
                    $syncInvoiceProductIds[] = $itemData['product_id'];

                    if (in_array($request->payment_status, ['paid', 'credit']) && $isBundleMain) {
                        $stockService->explodeBundleComponents($itemData['product_id'], $itemData['qty'], $transaction->id, $mainItem->id, $transaction->warehouse_id);
                    }
                }
                Product::bulkSyncStock(array_values(array_unique($syncInvoiceProductIds)));
                return $transaction;
            });
            return redirect()->route('admin.sales.invoices.show', $transaction->id)
                ->with('message', 'Invoice berhasil dibuat: ' . $transaction->invoice_number);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function showInvoice($id)
    {
        $transaction = Transaction::with(['user', 'customer', 'items.product.merek', 'items.batch.variant', 'payments', 'bankAccount', 'warehouse'])
            ->findOrFail($id);
        $setting = StoreSetting::getActiveSetting();
        return view('admin.sales.invoice.show', compact('transaction', 'setting'))->with('sb', 'SalesInvoices');
    }

    public function editInvoice($id)
    {
        $transaction = Transaction::with(['customer', 'items.product.merek', 'items.batch.variant'])
            ->findOrFail($id);
        
        $customers = Customer::orderBy('name')->get();
        $bankAccounts = \App\Models\BankAccount::where('is_active', true)->orderBy('bank_name')->get();
        
        $batches = ProductBatch::with(['product.merek', 'variant.netto'])
            ->withSisa()
            ->where('qty', '>', 0)
            ->whereHas('product', fn($q) => $q->where('status', 'Y'))
            ->get()
            ->sortBy(fn($batch) => ($batch->product->merek->name ?? '') . ' ' . ($batch->product->name ?? ''));

        $batchList = [];
        foreach ($batches as $batch) {
            $product     = $batch->product;
            $variant     = $batch->variant;
            $netto       = $variant ? $variant->netto : null;
            
            $merekName   = ($product && $product->merek) ? trim($product->merek->name) : '';
            $productName = trim($product->name ?? '');
            $nettoValue  = $netto ? trim($netto->netto_value ?? '') : '';
            $satuan      = $netto ? trim($netto->satuan ?? '') : '';
            $batchNo     = trim($batch->batch_no ?? '');
            
            // Format: Merek + Produk + Netto + Satuan + (batch)
            $parts = array_filter([$merekName, $productName, $nettoValue, $satuan]);
            $labelText = implode(' ', $parts);
            $fullText = $labelText . ' (Stok: ' . $batch->current_stock . ')';
            
            $batchList[] = [
                'id'        => $batch->id,
                'text'      => $fullText,
                'price'     => $batch->variant ? $batch->variant->getSellingPrice() : ($product->price_real > 0 ? $product->price_real : $product->price),
                'stock'     => $batch->current_stock,
                'buy_price' => $batch->buy_price ?? 0,
            ];
        }

        // Add bundles
        $bundles = Product::where('is_bundle', true)->where('status', 'Y')->with('merek')->get();
        foreach ($bundles as $bundle) {
            $merekName = $bundle->merek ? trim($bundle->merek->name) : '';
            $labelText = implode(' ', array_filter([$merekName, trim($bundle->name)]));
            
            $batchList[] = [
                'id'        => 'bundle-' . $bundle->id,
                'text'      => $labelText . ' (Bundling)',
                'price'     => $bundle->price > 0 ? $bundle->price : ($bundle->variants->first()->price ?? 0),
                'stock'     => 999,
                'buy_price' => 0,
            ];
        }

        return view('admin.sales.invoice.edit', compact('transaction', 'customers', 'batchList', 'bankAccounts'))
            ->with('sb', 'SalesInvoices');
    }

    public function updateInvoice(Request $request, $id)
    {
        $this->requireInvoiceAccess();
        $transaction = Transaction::findOrFail($id);

        if ($transaction->payment_status === 'paid' || $transaction->payments()->exists()) {
            return redirect()->back()->with('error', 'Invoice yang sudah lunas atau sudah memiliki pembayaran tidak dapat diubah.')->withInput();
        }

        // Format hanya dicek bila nomor diganti, supaya invoice lama dengan format lain tetap bisa disimpan
        $invoiceRules = ['nullable', 'string', 'max:50', 'unique:transactions,invoice_number,' . $transaction->id];
        if ($request->invoice_number && $request->invoice_number !== $transaction->invoice_number) {
            $invoiceRules[] = 'regex:' . InvoiceService::PATTERN;
        }

        $request->validate([
            'invoice_number' => $invoiceRules,
            'customer_id' => 'nullable|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'transaction_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'payment_method' => 'required|string|max:50',
            'payment_status' => 'required|in:draft,unpaid,paid,canceled,credit',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_batch_id' => 'required|string',
            'items.*.qty' => 'required|integer|min:1',
            'items.*.price' => 'required|numeric|min:0',
        ]);

        try {
            DB::transaction(function () use ($request, $transaction, $id) {
                $totalAmount   = 0;
                $itemsToCreate = [];
                
                foreach ($request->items as $item) {
                    $isBundle = str_starts_with($item['product_batch_id'], 'bundle-');
                    $qty      = (int) $item['qty'];
                    $price    = (float) $item['price'];
                    $subtotal = $price * $qty;
                    $totalAmount += $subtotal;

                    if ($isBundle) {
                        $bundleId = str_replace('bundle-', '', $item['product_batch_id']);
                        $product = Product::findOrFail($bundleId);
                        $batchId = null;
                        $buyPrice = 0;
                    } else {
                        $batch    = ProductBatch::with('product')->findOrFail($item['product_batch_id']);
                        $product  = $batch->product;
                        $batchId = $batch->id;
                        $buyPrice = $batch->buy_price ?? 0;
                    }

                    $itemsToCreate[] = [
                        'product_id'       => $product->id,
                        'product_batch_id' => $batchId,
                        'buy_price'        => $buyPrice,
                        'qty'              => $qty,
                        'price'            => $price,
                        'subtotal'         => $subtotal,
                        'is_bundle_main'   => $isBundle
                    ];
                }
                
                $otherFees = [];
                $otherFeesTotal = 0;
                if ($request->other_fees) {
                    $otherFees = json_decode($request->other_fees, true) ?? [];
                    foreach ($otherFees as $fee) {
                        $otherFeesTotal += (float)($fee['amount'] ?? 0);
                    }
                }
                $discountVal  = (float) ($request->discount ?? 0);
                $taxType      = $request->tax_type ?? $transaction->tax_type ?? 'none';
                $discountType = $request->discount_type ?? $transaction->discount_type ?? 'fixed';
                if ($taxType === 'ppn') {
                    // PPN dihitung setelah diskon
                    $taxAmount = max(0, $totalAmount - $discountVal) * 0.11;
                } else {
                    $taxAmount = (float) ($request->tax_amount ?? $transaction->tax_amount ?? 0);
                }
                $grandTotal   = ($totalAmount + $taxAmount) - $discountVal + $otherFeesTotal;
                $txDate = $request->transaction_date ? Carbon::parse($request->transaction_date) : $transaction->created_at;
                
                $transaction->update([
                    'invoice_number'   => $request->invoice_number ?: $transaction->invoice_number,
                    'customer_id'      => $request->customer_id,
                    'customer_name'    => $request->customer_name,
                    'customer_phone'   => $request->customer_phone,
                    'customer_address' => $request->customer_address,
                    'bank_account_id'  => $request->bank_account_id,
                    'notes'            => $request->notes,
                    'other_fees'       => $otherFees,
                    'total_amount'     => $grandTotal,
                    'discount'         => $discountVal,
                    'discount_type'    => $discountType,
                    'tax_type'         => $taxType,
                    'tax_amount'       => $taxAmount,
                    'payment_status'   => $request->payment_status,
                    'payment_method'   => $request->payment_method,
                    'due_date'         => $request->due_date,
                    'created_at'       => $txDate,
                ]);
                
                // Hapus items lama
                TransactionItem::where('transaction_id', $id)->delete();
                
                // Buat items baru
                $stockService = new \App\Services\StockService();
                foreach ($itemsToCreate as $itemData) {
                    $isBundleMain = $itemData['is_bundle_main'] ?? false;
                    unset($itemData['is_bundle_main']);

                    $itemData['transaction_id'] = $transaction->id;
                    $mainItem = TransactionItem::create($itemData);

                    if (in_array($request->payment_status, ['paid', 'credit']) && $isBundleMain) {
                        $stockService->explodeBundleComponents($itemData['product_id'], $itemData['qty'], $transaction->id, $mainItem->id, $transaction->warehouse_id);
                    }
                }
            });
            
            return redirect()->route('admin.sales.invoices.show', $transaction->id)
                ->with('message', 'Invoice berhasil diperbarui: ' . $transaction->invoice_number);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function printInvoice($id)
    {
        $transaction = Transaction::with(['user', 'customer', 'items.product.merek', 'items.batch.variant', 'payments', 'bankAccount', 'warehouse'])
            ->findOrFail($id);
        $setting = StoreSetting::getActiveSetting();
        return view('admin.sales.invoice.print', compact('transaction', 'setting'));
    }

    public function destroyInvoice($id)
    {
        $this->requireInvoiceAccess();
        $transaction = Transaction::with('items')->findOrFail($id);
        if ($reason = $transaction->deletionBlocker(auth()->user())) {
            return response()->json(['success' => false, 'message' => $reason]);
        }
        try {
            DB::transaction(function () use ($transaction) {
                // Model Jurnal: tanpa restore M (tidak pernah dikurangi); hapus baris lalu sync rumus.
                $syncProductIds = $transaction->items->pluck('product_id')->all();
                $transaction->items()->delete();
                $transaction->payments()->delete();
                $transaction->delete();
                Product::bulkSyncStock($syncProductIds);
            });
            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    public function uploadReceipt(Request $request, $id)
    {
        $this->requireInvoiceAccess();
        try {
            $request->validate([
                'receipt'      => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
                'amount'       => 'required|numeric|min:1',
                'payment_date' => 'required|date',
                'notes'        => 'nullable|string',
            ]);
            $transaction = Transaction::findOrFail($id);
            $dbPath = null;
            if ($request->hasFile('receipt')) {
                $file = $request->file('receipt');
                $filename = time() . '_' . $file->getClientOriginalName();
                $fullPath = public_path('uploads/receipts');
                if (!File::isDirectory($fullPath)) {
                    File::makeDirectory($fullPath, 0777, true, true);
                }
                $file->move($fullPath, $filename);
                $dbPath = 'uploads/receipts/' . $filename;
            }
            try {
                $transaction->recordPayment((float) $request->amount, $request->payment_date, null, $dbPath, $request->notes);
            } catch (\Throwable $e) {
                if ($dbPath && File::exists(public_path($dbPath))) {
                    File::delete(public_path($dbPath));
                }
                throw $e;
            }
            return redirect()->back()->with('message', 'Pembayaran berhasil dicatat.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Gagal mencatat pembayaran: ' . $e->getMessage());
        }
    }

    public function settlePayment(Request $request, $id)
    {
        $this->requireInvoiceAccess();
        $transaction = Transaction::with('items.batch.product')->findOrFail($id);
        if ($transaction->payment_status === 'paid') {
            return redirect()->back()->with('info', 'Invoice sudah lunas.');
        }
        try {
            DB::transaction(function () use ($transaction, $request) {
                $transaction = Transaction::lockForUpdate()->with('items.batch.product')->findOrFail($transaction->id);
                if ($transaction->payment_status === 'paid') {
                    throw new \Exception('Invoice sudah lunas.');
                }
                $transaction->ensureDownPaymentRecorded();
                if (!in_array($transaction->payment_status, ['paid', 'credit'])) {
                    foreach ($transaction->items as $item) {
                        if ($item->product_batch_id) {
                            $batch = $item->batch;
                            if ($batch && $batch->current_stock < $item->qty) {
                                throw new \Exception("Stok batch {$batch->batch_no} untuk produk {$item->product->name} tidak mencukupi (tersisa {$batch->current_stock}).");
                            }
                            // Model Jurnal: M tidak dikurangi; keluar tercatat via TI (masuk K).
                        }
                    }
                }
                $paidSoFar = $transaction->payments()->sum('amount');
                $balance = $transaction->total_amount - $paidSoFar;
                $dbPath = null;
                if ($request->hasFile('receipt')) {
                    $file = $request->file('receipt');
                    $filename = time() . '_settle_' . $file->getClientOriginalName();
                    $fullPath = public_path('uploads/receipts');
                    if (!File::isDirectory($fullPath)) {
                        File::makeDirectory($fullPath, 0777, true, true);
                    }
                    $file->move($fullPath, $filename);
                    $dbPath = 'uploads/receipts/' . $filename;
                }
                if ($balance > 0.01) {
                    TransactionPayment::create([
                        'transaction_id' => $transaction->id,
                        'amount'         => $balance,
                        'payment_date'   => Carbon::now(),
                        'payment_method' => $request->payment_method ?? $transaction->payment_method,
                        'payment_receipt' => $dbPath,
                        'notes'          => 'Pelunasan',
                    ]);
                }
                $transaction->update([
                    'payment_status' => 'paid',
                    'payment_method' => $request->payment_method ?? $transaction->payment_method,
                    'is_dp' => false,
                ]);
            });
            return redirect()->back()->with('message', 'Invoice #' . $transaction->invoice_number . ' telah dilunasi.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Gagal melunasi invoice: ' . $e->getMessage());
        }
    }

    public function receipts()
    {
        if (!auth()->user()->hasPermission('access_sales_receipts') && !auth()->user()->hasPermission('access_sales_pusat')) {
            abort(403, 'Anda tidak memiliki akses ke Kuitansi.');
        }
        return view('admin.sales.receipt.index')->with('sb', 'SalesReceipts');
    }

    public function getReceipts(Request $request)
    {
        if ($request->ajax()) {
            $query = Transaction::with(['user', 'customer', 'payments'])
                ->where('payment_status', 'paid');

            if ($request->has('start_date') && !empty($request->start_date)) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }

            if ($request->has('end_date') && !empty($request->end_date)) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }

            $data = $query->latest();
            return DataTables::of($data)
                ->addIndexColumn()
                ->editColumn('created_at', fn($row) => Carbon::parse($row->created_at)->format('d/m/Y H:i'))
                ->editColumn('total_amount', fn($row) => 'Rp ' . number_format($row->total_amount, 0, ',', '.'))
                ->addColumn('action', function ($row) {
                    return '<a href="' . route('admin.sales.receipts.print', $row->id) . '" target="_blank" class="btn btn-sm btn-primary" title="Cetak Kwitansi"><i class="fas fa-print"></i></a>';
                })
                ->make(true);
        }
    }

    public function printReceipt($id)
    {
        $transaction = Transaction::with(['user', 'customer', 'payments'])->findOrFail($id);
        $setting = StoreSetting::getActiveSetting();
        return view('admin.sales.receipt.print', compact('transaction', 'setting'));
    }

    public function deliveryNotes()
    {
        if (!auth()->user()->hasPermission('access_sales_delivery_notes') && !auth()->user()->hasPermission('access_sales_pusat')) {
            abort(403, 'Anda tidak memiliki akses ke Surat Jalan.');
        }
        return view('admin.sales.delivery_note.index')->with('sb', 'SalesDeliveryNotes');
    }

    public function getDeliveryNotes(Request $request)
        {
            if ($request->ajax()) {
                $query = \App\Models\DeliveryNote::with(['customer']);

                if ($request->has('delivery_type') && !empty($request->delivery_type)) {
                    $query->where('delivery_type', $request->delivery_type);
                }

                if ($request->has('start_date') && !empty($request->start_date)) {
                    $query->whereDate('transaction_date', '>=', $request->start_date);
                }

                if ($request->has('end_date') && !empty($request->end_date)) {
                    $query->whereDate('transaction_date', '<=', $request->end_date);
                }

                $data = $query->latest();

                return DataTables::of($data)
                    ->addIndexColumn()
                    ->addColumn('delivery_note_no', function($row) {
                        return $row->delivery_note_no ?? '-';
                    })
                    ->addColumn('customer_name', function($row) {
                        return $row->customer ? $row->customer->name : ($row->customer_name ?? '-');
                    })
                    ->addColumn('transaction_date', function($row) {
                        return \Carbon\Carbon::parse($row->transaction_date)->format('d/m/Y');
                    })
                    ->addColumn('action', function ($row) {
                        $isFinance = auth()->user()->isFinance();
                        $editBtn = !$isFinance ? '<a class="dropdown-item has-icon" href="' . route('admin.sales.delivery_notes.edit', $row->id) . '"><i class="fas fa-edit text-warning"></i> Edit</a>' : '';
                        $deleteBtn = !$isFinance ? '
                                <div class="dropdown-divider"></div>
                                <a class="dropdown-item has-icon text-danger" href="javascript:void(0)" onclick="deleteDeliveryNote(' . $row->id . ')"><i class="fas fa-trash"></i> Hapus</a>' : '';

                        return '
                        <div class="dropdown d-inline dropleft">
                            <button type="button" class="btn btn-action-custom btn-sm dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                Action
                            </button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item has-icon" href="' . route('admin.sales.delivery_notes.show', $row->id) . '"><i class="fas fa-eye text-info"></i> Detail</a>
                                ' . $editBtn . '
                                <a class="dropdown-item has-icon" href="' . route('admin.sales.delivery_notes.print', $row->id) . '" target="_blank"><i class="fas fa-print text-primary"></i> Cetak</a>
                                ' . $deleteBtn . '
                            </div>
                        </div>';
                    })
                    ->rawColumns(['action'])
                    ->make(true);
            }
        }


    public function createDeliveryNote()
    {
        $customers = Customer::orderBy('name')->get();
        
        $batches = ProductBatch::with(['product.merek', 'variant.netto'])
            ->where('qty', '>', 0)
            ->whereHas('product', fn($q) => $q->where('status', 'Y'))
            ->get();

        $batchList = [];
        foreach ($batches as $batch) {
            $product     = $batch->product;
            $merekName   = ($product && $product->merek) ? trim($product->merek->name) : '';
            $productName = trim($product->name ?? '');
            $variantName = $batch->variant ? trim($batch->variant->variant_name) : '';
            $nettoName   = ($batch->variant && $batch->variant->netto) ? $batch->variant->netto->name : '';
            
            $labelText = implode(' ', array_filter([$merekName, $productName, $variantName]));
            $batchList[] = [
                'id'        => $batch->id,
                'text'      => $labelText . ' (' . $batch->batch_no . ' - ' . $batch->qty . ')',
                'stock'     => $batch->qty,
                'netto'     => $nettoName,
            ];
        }

        // Get Netto attribute group and its attributes
        $nettoGroup = \App\Models\AttributeGroup::where('code', 'netto')->orWhere('name', 'Netto')->first();
        $nettoAttributes = $nettoGroup ? $nettoGroup->attributes()->orderBy('name')->get() : collect();

        return view('admin.sales.delivery_note.create', compact('customers', 'batchList', 'nettoAttributes'))
            ->with('sb', 'SalesDeliveryNotes');
    }

    public function storeDeliveryNote(Request $request)
    {
        $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'delivery_address' => 'nullable|string|max:500',
            'transaction_date' => 'nullable|date',
            'delivery_type' => 'required|string|max:50',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_batch_id' => 'required|exists:product_batches,id,deleted_at,NULL',
            'items.*.qty' => 'required|integer|min:1',
        ]);

        try {
            DB::transaction(function () use ($request) {
                $txDate = $request->transaction_date ? Carbon::parse($request->transaction_date) : Carbon::now();
                
                // Generate nomor surat jalan: SJ/BL/[RomanMonth]/[YY]/[MonthlySequence]
                $romanMonths = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
                $romanMonth = $romanMonths[$txDate->month - 1];
                $year = $txDate->format('y'); // 2 digit year
                
                $lastDN = \App\Models\DeliveryNote::whereYear('transaction_date', $txDate->year)
                    ->whereMonth('transaction_date', $txDate->month)
                    ->orderBy('id', 'desc')
                    ->first();
                
                $lastNumber = 0;
                if ($lastDN && $lastDN->delivery_note_no) {
                    // Extract last number from format SJ/BL/II/26/0001
                    $parts = explode('/', $lastDN->delivery_note_no);
                    if (count($parts) === 5) {
                        $lastNumber = (int) $parts[4];
                    }
                }
                
                $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
                $deliveryNoteNo = "SJ/BL/{$romanMonth}/{$year}/{$newNumber}";
                
                // Simpan ke tabel delivery_notes
                $deliveryNote = \App\Models\DeliveryNote::create([
                    'user_id'            => auth()->id(),
                    'customer_id'        => $request->customer_id,
                    'customer_name'      => $request->customer_name,
                    'customer_phone'     => $request->customer_phone,
                    'delivery_address'   => $request->delivery_address,
                    'delivery_note_no'   => $deliveryNoteNo,
                    'transaction_date'   => $txDate,
                    'delivery_type'      => $request->delivery_type,
                    'notes'              => $request->notes,
                ]);

                // Simpan items ke tabel delivery_note_items (tanpa mengurangi stok)
                foreach ($request->items as $item) {
                    $batch = ProductBatch::with('product')->findOrFail($item['product_batch_id']);
                    $qty = (int) $item['qty'];

                    \App\Models\DeliveryNoteItem::create([
                        'delivery_note_id' => $deliveryNote->id,
                        'product_id'       => $batch->product_id,
                        'product_batch_id' => $batch->id,
                        'qty'              => $qty,
                        'description'      => $item['description'] ?? null,
                        'satuan'           => $item['satuan'] ?? null,
                    ]);
                }
            });

            return redirect()->route('admin.sales.delivery_notes.index')
                ->with('message', 'Surat Jalan manual berhasil dibuat.');
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }
    }

    public function showDeliveryNote($id)
    {
        $deliveryNote = \App\Models\DeliveryNote::with(['user', 'customer', 'items.product.merek', 'items.batch.variant.netto'])
            ->findOrFail($id);
        $setting = StoreSetting::getActiveSetting();
        return view('admin.sales.delivery_note.show', compact('deliveryNote', 'setting'))->with('sb', 'SalesDeliveryNotes');
    }

    public function printDeliveryNote($id)
    {
        $deliveryNote = \App\Models\DeliveryNote::with(['user', 'customer', 'items.product.merek', 'items.batch.variant.netto'])->findOrFail($id);
        $storeSetting = StoreSetting::find(1);
        return view('admin.sales.delivery_note.print', compact('deliveryNote', 'storeSetting'));
    }

    public function destroyDeliveryNote($id)
    {
        try {
            DB::transaction(function () use ($id) {
                $deliveryNote = \App\Models\DeliveryNote::with('items.batch.product')->findOrFail($id);

                // Model Jurnal: hapus SJ tidak mengembalikan M (pembuatan SJ tidak mengurangi M).
                // Hapus items dan delivery note
                $deliveryNote->items()->delete();
                $deliveryNote->delete();
            });

            return response()->json([
                'success' => true,
                'message' => 'Surat Jalan berhasil dihapus dan stok dikembalikan.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus: ' . $e->getMessage()
            ], 500);
        }
    }

    public function editDeliveryNote($id)
    {
        $deliveryNote = \App\Models\DeliveryNote::with(['customer', 'items.product.merek', 'items.batch.variant'])
            ->findOrFail($id);
        
        $customers = Customer::orderBy('name')->get();
        
        $batches = ProductBatch::with(['product.merek', 'variant'])
            ->where('qty', '>', 0)
            ->whereHas('product', fn($q) => $q->where('status', 'Y'))
            ->get()
            ->sortBy(fn($batch) => ($batch->product->merek->name ?? '') . ' ' . ($batch->product->name ?? ''));

        $batchList = [];
        foreach ($batches as $batch) {
            $product     = $batch->product;
            $merekName   = ($product && $product->merek) ? trim($product->merek->name) : '';
            $productName = trim($product->name ?? '');
            $variantName = $batch->variant ? trim($batch->variant->variant_name) : '';
            
            $originalParts = array_filter([$merekName, $productName, $variantName]);
            $finalParts = [];
            foreach ($originalParts as $p1) {
                $isSubPart = false;
                foreach ($originalParts as $p2) {
                    if ($p1 !== $p2 && stripos($p2, $p1) !== false && strlen($p2) > strlen($p1)) {
                        $isSubPart = true;
                        break;
                    }
                }
                if (!$isSubPart) {
                    $finalParts[] = $p1;
                }
            }
            $labelText = implode(' ', array_unique($finalParts));
            $nettoName = ($batch->variant && $batch->variant->netto) ? $batch->variant->netto->name : '';
            $batchList[] = [
                'id'        => $batch->id,
                'text'      => $labelText . ' (' . $batch->batch_no . ' - ' . $batch->qty . ')',
                'price'     => $batch->variant->price ?? ($product->price_real > 0 ? $product->price_real : $product->price),
                'stock'     => $batch->qty,
                'buy_price' => $batch->buy_price ?? 0,
                'netto'     => $nettoName,
            ];
        }

        // Get Netto attribute group and its attributes
        $nettoGroup = \App\Models\AttributeGroup::where('code', 'netto')->orWhere('name', 'Netto')->first();
        $nettoAttributes = $nettoGroup ? $nettoGroup->attributes()->orderBy('name')->get() : collect();

        return view('admin.sales.delivery_note.edit', compact('deliveryNote', 'customers', 'batchList', 'nettoAttributes'))
            ->with('sb', 'SalesDeliveryNotes');
    }

    public function updateDeliveryNote(Request $request, $id)
    {
        $deliveryNote = \App\Models\DeliveryNote::findOrFail($id);
        
        $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'delivery_address' => 'nullable|string|max:500',
            'transaction_date' => 'nullable|date',
            'delivery_type' => 'required|string|max:50',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_batch_id' => 'required|exists:product_batches,id,deleted_at,NULL',
            'items.*.qty' => 'required|integer|min:1',
        ]);

        try {
            DB::transaction(function () use ($request, $deliveryNote, $id) {
                $txDate = $request->transaction_date ? Carbon::parse($request->transaction_date) : $deliveryNote->transaction_date;
                
                $deliveryNote->update([
                    'customer_id'      => $request->customer_id,
                    'customer_name'    => $request->customer_name,
                    'customer_phone'   => $request->customer_phone,
                    'delivery_address' => $request->delivery_address,
                    'transaction_date' => $txDate,
                    'delivery_type'    => $request->delivery_type,
                    'notes'            => $request->notes,
                ]);
                
                // Hapus items lama
                \App\Models\DeliveryNoteItem::where('delivery_note_id', $id)->delete();
                
                // Buat items baru
                foreach ($request->items as $item) {
                    $batch = ProductBatch::with('product')->findOrFail($item['product_batch_id']);
                    $qty = (int) $item['qty'];

                    \App\Models\DeliveryNoteItem::create([
                        'delivery_note_id' => $deliveryNote->id,
                        'product_id'       => $batch->product_id,
                        'product_batch_id' => $batch->id,
                        'qty'              => $qty,
                        'description'      => $item['description'] ?? null,
                        'satuan'           => $item['satuan'] ?? null,
                    ]);
                }
            });
            
            return redirect()->route('admin.sales.delivery_notes.index')
                ->with('message', 'Surat Jalan berhasil diperbarui: ' . $deliveryNote->delivery_note_no);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', $e->getMessage())->withInput();
        }
    }

}
