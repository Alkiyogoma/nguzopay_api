<?php

namespace App\Http\Controllers\Api\V1\Merchant;

use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Services\ControlNumberService;
use App\Domain\Billing\Services\InvoiceService;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Collections\Providers\MockProvider;
use App\Domain\Collections\Providers\ProviderRegistry;
use App\Domain\Collections\Services\PaymentIntentService;
use App\Domain\Collections\Services\WebhookIngestor;
use App\Domain\Developers\Models\ApiKey;
use App\Domain\Payouts\Services\PayoutService;
use App\Domain\Platform\Services\AuditLogger;
use App\Exceptions\ActionFailed;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\InvoiceResource;
use App\Http\Resources\PaymentIntentResource;
use App\Http\Resources\PaymentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The merchant API (D-028): what a merchant's own system may do with an API key.
 * The key fixes the business, so nothing here takes a business id.
 */
class MerchantApiController extends Controller
{
    private function business(Request $request): Business
    {
        return $request->attributes->get('business');
    }

    public function balance(Request $request, PayoutService $payouts): JsonResponse
    {
        $b = $payouts->balance($this->business($request));

        return response()->json(['data' => ['currency' => 'TZS', 'available' => $b['available'], 'reserved' => $b['reserved'], 'owed' => $b['owed']]]);
    }

    public function payments(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'customer_id' => ['nullable', 'string']]);

        return PaymentResource::collection(
            Payment::where('business_id', $this->business($request)->id)->with('customer')
                ->when($f['from'] ?? null, fn ($q, $d) => $q->where('paid_at', '>=', $d))
                ->when($f['to'] ?? null, fn ($q, $d) => $q->where('paid_at', '<=', $d.' 23:59:59'))
                ->when($f['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
                ->latest('paid_at')->paginate(min(100, (int) $request->query('per_page', 25)))
        );
    }

    public function payment(Request $request, string $id): PaymentResource
    {
        return new PaymentResource(Payment::where('business_id', $this->business($request)->id)->with('customer', 'allocations.invoice')->findOrFail($id));
    }

    public function requestPayment(Request $request, PaymentIntentService $intents): JsonResponse
    {
        $data = $request->validate([
            'invoice_id' => ['nullable', 'string'],
            'customer_id' => ['nullable', 'string'],
            'amount' => ['required', 'integer', 'min:1'],
            'operator' => ['nullable', Rule::enum(MobileOperator::class)],
            // One of the business's switched-on providers (D-043); default: its
            // default provider. Includes DRC rails (gofreshpay / gofreshpay_card)
            // so a DRC-facing integrator like DarSMS can route explicitly; the
            // validator stays aligned with ProviderRegistry::MAP.
            'provider' => ['nullable', Rule::in(['snippe', 'selcom', 'azampay', 'gofreshpay', 'gofreshpay_card', 'mock'])],
            'description' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'metadata' => ['nullable', 'array'],
        ]);
        $data['phone'] = $this->phone($request);
        $data['idempotency_key'] ??= $request->header('Idempotency-Key');
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');
        $data['metadata'] = ($data['metadata'] ?? []) + ['api_key' => $key->prefix];

        $intent = $intents->create($this->business($request), $data);

        return (new PaymentIntentResource($intent->load('customer', 'invoice', 'attempts')))->response()->setStatusCode($intent->wasRecentlyCreated ? 201 : 200);
    }

    /** Bank-account debit with the payer's one-time code (Azampay bank checkout). */
    public function requestBankPayment(Request $request, PaymentIntentService $intents): JsonResponse
    {
        $data = $request->validate([
            'invoice_id' => ['nullable', 'string'],
            'customer_id' => ['nullable', 'string'],
            'amount' => ['required', 'integer', 'min:1'],
            'description' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'metadata' => ['nullable', 'array'],
        ]);
        $data['phone'] = $this->phone($request);
        $data['idempotency_key'] ??= $request->header('Idempotency-Key');
        /** @var ApiKey $key */
        $key = $request->attributes->get('api_key');
        $data['metadata'] = ($data['metadata'] ?? []) + ['api_key' => $key->prefix];

        $intent = $intents->createBankCheckout($this->business($request), $data, $this->bankCheckout($request));
        $resource = new PaymentIntentResource($intent->load('customer', 'invoice', 'attempts'));
        if ($intent->status === IntentStatus::Failed) {
            throw new ActionFailed($intent->failure_reason ?: 'The bank declined the payment.', 'payment_failed', $resource);
        }

        return $resource->response()->setStatusCode($intent->wasRecentlyCreated ? 201 : 200);
    }

    public function paymentRequest(Request $request, string $id): PaymentIntentResource
    {
        return new PaymentIntentResource(PaymentIntent::where('business_id', $this->business($request)->id)->with('customer', 'invoice', 'attempts', 'payment')->findOrFail($id));
    }

    public function customers(Request $request): AnonymousResourceCollection
    {
        $q = $request->query('q');

        return CustomerResource::collection(
            Customer::where('business_id', $this->business($request)->id)->with('accountNumber', 'group')
                ->when($q, fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('reference', $q)->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', (string) $q).'%')))
                ->latest()->paginate(min(100, (int) $request->query('per_page', 25)))
        );
    }

    public function createCustomer(Request $request, AuditLogger $audit, ControlNumberService $controls): JsonResponse
    {
        $business = $this->business($request);
        // `reference` is unique per business. We used to let the unique rule
        // reject duplicates (422), which pushed callers like DarSMS into retry
        // loops that created a fresh customer with no reference each time.
        // Now a repeat on the same reference returns the existing record 200,
        // so one business + one reference → one customer, and the admin view
        // shows one row per actual payer instead of one row per push.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'reference' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'metadata' => ['nullable', 'array'],
        ]);
        if ($request->filled('phone')) {
            $data['phone'] = $this->phone($request, 'phone', required: false);
        }

        if (! empty($data['reference'])) {
            $existing = $business->customers()->where('reference', $data['reference'])->first();
            if ($existing) {
                return (new CustomerResource($existing->load('accountNumber', 'group')))->response()->setStatusCode(200);
            }
        }

        $customer = new Customer($data);
        $customer->business_id = $business->id;
        $customer->save();
        $controls->forCustomer($customer);
        $audit->record('customer.created', $customer, ['name' => $customer->name, 'via' => 'api'], business: $business);

        return (new CustomerResource($customer->load('accountNumber', 'group')))->response()->setStatusCode(201);
    }

    public function invoices(Request $request): AnonymousResourceCollection
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'partially_paid', 'paid', 'void'])],
            'customer_id' => ['nullable', 'string'],
            'external_reference' => ['nullable', 'string', 'max:64'],
        ]);

        return InvoiceResource::collection(
            Invoice::where('business_id', $this->business($request)->id)->with('customer', 'controlNumber')
                ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
                ->when($f['customer_id'] ?? null, fn ($q, $id) => $q->where('customer_id', $id))
                ->when($f['external_reference'] ?? null, fn ($q, $r) => $q->where('external_reference', $r))
                ->latest()->paginate(min(100, (int) $request->query('per_page', 25)))
        );
    }

    public function invoice(Request $request, string $id): InvoiceResource
    {
        return new InvoiceResource(Invoice::where('business_id', $this->business($request)->id)->with('customer', 'controlNumber', 'lines', 'installments')->findOrFail($id));
    }

    /**
     * Create an invoice for a customer. Idempotent on `external_reference`: a
     * repeat with the same reference returns the original invoice unchanged,
     * so merchant systems (e.g. DarSMS auto-provisioning per SMS purchase) can
     * retry safely without creating duplicates in the admin ledger.
     */
    public function createInvoice(Request $request, InvoiceService $invoices): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'string'],
            'description' => ['nullable', 'string', 'max:255'],
            'allow_partial' => ['nullable', 'boolean'],
            'min_amount' => ['nullable', 'integer', 'min:1'],
            'due_date' => ['nullable', 'date'],
            'external_reference' => ['nullable', 'string', 'max:64'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.description' => ['required', 'string', 'max:255'],
            'lines.*.quantity' => ['nullable', 'integer', 'min:1'],
            'lines.*.unit_amount' => ['required', 'integer', 'min:1'],
            'installments' => ['nullable', 'array'],
            'installments.*.due_date' => ['nullable', 'date'],
            'installments.*.amount' => ['required_with:installments', 'integer', 'min:1'],
        ]);
        $business = $this->business($request);
        if (! $business->customers()->whereKey($data['customer_id'])->exists()) {
            throw ValidationException::withMessages(['customer_id' => 'Customer not found.']);
        }

        $invoice = $invoices->create($business, $data);
        $resource = new InvoiceResource($invoice->load('customer', 'controlNumber', 'lines', 'installments'));

        return $resource->response()->setStatusCode($invoice->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Sandbox only: complete or fail a test (mock) payment request, as the payer would.
     * Refused in production and for real providers.
     */
    public function simulate(Request $request, string $id, ProviderRegistry $providers, WebhookIngestor $ingestor): PaymentIntentResource
    {
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['success', 'failure'])],
            'amount' => ['nullable', 'integer', 'min:1'],
        ]);
        $intent = PaymentIntent::where('business_id', $this->business($request)->id)->findOrFail($id);
        $attempt = $intent->attempts()->reorder('id', 'desc')->first();

        if (app()->isProduction() || ! $attempt || $attempt->provider !== 'mock' || ! $providers->isEnabled('mock')) {
            throw ValidationException::withMessages(['outcome' => 'Only sandbox (mock) payment requests can be simulated.']);
        }

        $webhook = app(MockProvider::class)->simulate($attempt->load('intent'), $data['outcome'], $data['amount'] ?? null);
        $ingestor->ingest('mock', Request::create('/api/v1/webhooks/mock', 'POST', server: [
            'HTTP_X_MOCK_SIGNATURE' => $webhook['signature'],
            'CONTENT_TYPE' => 'application/json',
        ], content: $webhook['body']));

        return new PaymentIntentResource($intent->refresh()->load('customer', 'invoice', 'attempts', 'payment'));
    }
}
