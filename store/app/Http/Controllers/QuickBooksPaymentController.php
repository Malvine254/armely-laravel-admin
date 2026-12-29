<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Quote;
use App\Services\QuickBooksPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuickBooksPaymentController extends Controller
{
    public function __construct(private readonly QuickBooksPaymentService $quickBooksPaymentService)
    {
    }

    public function createInvoiceCheckoutSession(Request $request, string $invoiceNumber): JsonResponse
    {
        $user = $request->user();
        $invoice = Invoice::where('user_id', $user->id)
            ->where('invoice_number', $invoiceNumber)
            ->firstOrFail();

        if (!$invoice->isPayable()) {
            return response()->json(['success' => false, 'message' => 'This invoice is not payable.'], 422);
        }

        if ($this->combinedInvoiceHasExpiredOrInvalidSources($invoice, (int) $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'This combined invoice has an expired quote or unverifiable source. Please contact support.',
            ], 422);
        }

        $quoteMapByOrderNumber = $this->getInvoiceQuoteMap($user->id, collect([$invoice]));
        $quote = $quoteMapByOrderNumber[(string) ($invoice->order_number ?? '')] ?? null;
        if ($this->isQuoteExpiredForPayment($quote)) {
            if ($quote && $quote->status !== 'expired') {
                $quote->update(['status' => 'expired']);
            }

            return response()->json([
                'success' => false,
                'message' => 'This quote has expired for payment. Re-open the quote and submit it for approval again.',
            ], 422);
        }

        try {
            $result = $this->quickBooksPaymentService->createInvoiceCheckout($invoice, $user);

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function createBulkInvoiceCheckoutSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'invoice_numbers' => ['required', 'array', 'min:1'],
            'invoice_numbers.*' => ['required', 'string'],
        ]);

        $user = $request->user();
        $invoiceNumbers = array_values(array_unique(array_map('trim', $validated['invoice_numbers'])));

        $invoices = Invoice::where('user_id', $user->id)
            ->whereIn('invoice_number', $invoiceNumbers)
            ->get();

        $foundNumbers = $invoices->pluck('invoice_number')->all();
        $missing = array_values(array_diff($invoiceNumbers, $foundNumbers));
        if (!empty($missing)) {
            return response()->json([
                'success' => false,
                'message' => 'Some invoices were not found for your account.',
                'data' => ['missing' => $missing],
            ], 404);
        }

        $blocked = $invoices->reject(fn (Invoice $invoice) => $invoice->isPayable())
            ->pluck('invoice_number')->values()->all();
        if ($blocked !== []) {
            return response()->json([
                'success' => false,
                'message' => 'Some selected invoices are not payable.',
                'data' => ['blocked_invoice_numbers' => $blocked],
            ], 422);
        }
        $payable = $invoices->values();

        $quoteMapByOrderNumber = $this->getInvoiceQuoteMap($user->id, $payable);
        $blockedInvoices = $payable
            ->filter(function (Invoice $invoice) use ($quoteMapByOrderNumber) {
                $quote = $quoteMapByOrderNumber[(string) ($invoice->order_number ?? '')] ?? null;
                return $this->isQuoteExpiredForPayment($quote)
                    || $this->combinedInvoiceHasExpiredOrInvalidSources($invoice, (int) $invoice->user_id);
            })
            ->pluck('invoice_number')
            ->values()
            ->all();

        if (!empty($blockedInvoices)) {
            return response()->json([
                'success' => false,
                'message' => 'Some invoices have expired quotes or unverifiable sources. Please contact support.',
                'data' => ['blocked_invoice_numbers' => $blockedInvoices],
            ], 422);
        }

        if ($payable->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No payable balance found for selected invoices.',
            ], 400);
        }

        try {
            $result = $this->quickBooksPaymentService->createBulkInvoiceCheckout($payable, $user);

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function listSavedPaymentMethods(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'provider' => 'quickbooks',
                'supports_saved_methods' => false,
                'consent' => false,
                'cards' => [],
                'default_payment_method_id' => null,
            ],
            'message' => 'QuickBooks payment methods are managed in hosted checkout.',
        ]);
    }

    public function payInvoiceWithDefaultCard(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    public function payBulkInvoicesWithDefaultCard(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    public function updatePaymentMethodConsent(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    public function createSetupIntent(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    public function attachPaymentMethod(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    public function updateDefaultPaymentMethod(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    public function removePaymentMethod(): JsonResponse
    {
        return $this->unsupportedSavedMethodAction();
    }

    private function unsupportedSavedMethodAction(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'QuickBooks saved payment methods are not managed in Armely. Start payment from the invoice to use QuickBooks checkout.',
        ], 422);
    }

    private function isQuoteExpiredForPayment(?Quote $quote): bool
    {
        if (!$quote) {
            return false;
        }

        if ($quote->status === 'expired') {
            return true;
        }

        return $quote->status === 'approved'
            && $quote->expires_at
            && $quote->expires_at->isPast();
    }

    private function combinedInvoiceHasExpiredOrInvalidSources(Invoice $invoice, int $userId): bool
    {
        $rootRaw = is_array($invoice->raw_data) ? $invoice->raw_data : [];
        if (($rootRaw['source'] ?? null) !== 'combined-invoice'
            && !str_starts_with((string) $invoice->invoice_number, 'COMBINED-')) {
            return false;
        }

        $pending = [$invoice];
        $visited = [];
        $sourceOrders = [];

        while ($pending !== []) {
            $current = array_pop($pending);
            $number = (string) $current->invoice_number;
            if (isset($visited[$number]) || count($visited) >= 1000) {
                return true;
            }
            $visited[$number] = true;
            $raw = is_array($current->raw_data) ? $current->raw_data : [];
            $combined = ($raw['source'] ?? null) === 'combined-invoice'
                || str_starts_with($number, 'COMBINED-');

            if (!$combined) {
                if ($current->order_number) {
                    $sourceOrders[] = (string) $current->order_number;
                }
                continue;
            }

            $numbers = $raw['source_invoice_numbers'] ?? null;
            if ($current->order_number || !is_array($numbers) || !array_is_list($numbers)
                || count($numbers) < 2 || count($numbers) > 1000 - count($visited) - count($pending)) {
                return true;
            }
            foreach ($numbers as $sourceNumber) {
                if (!is_string($sourceNumber) || trim($sourceNumber) === '') {
                    return true;
                }
            }
            if (count($numbers) !== count(array_unique($numbers))) {
                return true;
            }
            $sources = Invoice::where('user_id', $userId)
                ->whereIn('invoice_number', $numbers)
                ->get()
                ->keyBy('invoice_number');
            if ($sources->count() !== count($numbers)) {
                return true;
            }
            foreach ($numbers as $sourceNumber) {
                $source = $sources->get($sourceNumber);
                $sourceRaw = $source && is_array($source->raw_data) ? $source->raw_data : [];
                if (!$source || $source->status !== 'merged'
                    || ($sourceRaw['merged_into_invoice_number'] ?? null) !== $number) {
                    return true;
                }
                $pending[] = $source;
            }
        }

        if ($sourceOrders === []) {
            return false;
        }

        $sourceOrders = array_values(array_unique($sourceOrders));
        $orders = Order::where('user_id', $userId)->whereIn('order_number', $sourceOrders)->get();
        if ($orders->count() !== count($sourceOrders)) {
            return true;
        }
        foreach ($orders as $order) {
            if (!$order->quote_id) {
                continue;
            }
            $quote = Quote::where('user_id', $userId)->where('quote_id', $order->quote_id)->first();
            if (!$quote || $this->isQuoteExpiredForPayment($quote)) {
                return true;
            }
        }

        return false;
    }

    private function getInvoiceQuoteMap($userId, $invoices): array
    {
        $orderNumbers = $invoices
            ->pluck('order_number')
            ->filter()
            ->unique()
            ->values();

        if ($orderNumbers->isEmpty()) {
            return [];
        }

        $orderRows = Order::query()
            ->select(['order_number', 'quote_id'])
            ->whereIn('order_number', $orderNumbers)
            ->get();

        $quoteIds = $orderRows
            ->pluck('quote_id')
            ->filter()
            ->unique()
            ->values();

        if ($quoteIds->isEmpty()) {
            return [];
        }

        $quotesById = Quote::query()
            ->where('user_id', $userId)
            ->whereIn('quote_id', $quoteIds)
            ->get()
            ->keyBy('quote_id');

        $invoiceQuoteMap = [];
        foreach ($orderRows as $orderRow) {
            if (!empty($orderRow->order_number) && !empty($orderRow->quote_id)) {
                $invoiceQuoteMap[(string) $orderRow->order_number] = $quotesById->get((string) $orderRow->quote_id);
            }
        }

        return $invoiceQuoteMap;
    }
}