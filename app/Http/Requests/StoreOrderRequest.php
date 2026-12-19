<?php

namespace App\Http\Requests;

use App\GoodsPayment;
use App\Models\Order;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use App\Support\BookingRules;
use App\Support\CustomerIdentity;
use App\Support\OrderContent;
use App\Support\PhoneNumber;
use App\Support\PortalTextPolicy;
use App\Support\PostalCodeResolver;
use App\Support\ShippingQuote;
use App\Support\TextFields;
use App\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class StoreOrderRequest extends FormRequest
{
    /** @var array<string, array<int, string>> */
    private array $locationErrors = [];

    protected function prepareForValidation(): void
    {
        $this->merge(PortalTextPolicy::normalizeFields($this->only(['store_name', 'business_type', 'business_description'])));
        if ($phone = PhoneNumber::normalize($this->input('recipient_phone'))) {
            $this->merge(['recipient_phone' => $phone]);
        }
        $category = $this->input('category');
        if (is_string($category) && $category !== 'custom' && isset(OrderContent::Categories[$category])
            && $this->input('content_description') === OrderContent::Categories[$category]) {
            $this->merge(['content_description' => null]);
        }
        if ($this->missing('sender_type') && $this->user()?->role === UserRole::Customer) {
            $this->merge(['sender_type' => $this->user()->sender_type]);
        }
        if ($this->missing('sender_type') && $this->user()?->role === UserRole::Admin && $this->filled('customer_id') && is_scalar($this->input('customer_id'))) {
            $customer = User::where('role', UserRole::Customer)->where('is_active', true)->where('slug', $this->input('customer_id'))->first();
            if ($customer) {
                $this->merge(['sender_type' => $customer->sender_type]);
            }
        }

        if (! is_string($this->input('delivery_city')) || ! $this->filled('delivery_postal_code') || ! is_string($this->input('delivery_postal_code'))) {
            return;
        }
        foreach (['delivery_zone', 'delivery_address', 'shipping_type', 'delivery_province', 'delivery_region'] as $field) {
            if ($this->input($field) !== null && ! is_string($this->input($field))) {
                return;
            }
        }
        try {
            $place = app(PostalCodeResolver::class)->canonical($this->input('delivery_city'), $this->input('delivery_postal_code'), $this->input('delivery_province'), $this->input('delivery_region'));
            $location = ['delivery_city' => $place['name'], 'delivery_postal_code' => $place['postal_code']];
            foreach (['province', 'region'] as $field) {
                if ($this->filled('delivery_'.$field)) {
                    $location['delivery_'.$field] = $place[$field];
                }
            }
            $this->merge($location);
            $mismatch = $this->keepsDestination() ? null : ShippingQuote::serviceMismatch($this->input('shipping_type') ?? 'regional', $place);
            if ($mismatch) {
                $this->locationErrors = ['shipping_type' => [$mismatch]];
            }
        } catch (ValidationException $exception) {
            $this->locationErrors = $exception->errors();
        }
    }

    /** Una richiesta già creata con questi dati resta modificabile: il controllo sul servizio vale per le nuove destinazioni. */
    private function keepsDestination(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order && $order->shipping_type === ($this->input('shipping_type') ?? 'regional')
            && $order->delivery_city === $this->input('delivery_city') && $order->delivery_postal_code === $this->input('delivery_postal_code');
    }

    public function validated(mixed $key = null, mixed $default = null): mixed
    {
        $data = ShippingQuote::measurements(parent::validated());
        validator($data, [
            'weight_kg' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'max_dimension_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
        ])->validate();

        return data_get($data, $key, $default);
    }

    protected function getRedirectUrl(): string
    {
        return $this->routeIs('orders.store', 'orders.checkout.edit') ? route('orders.create') : parent::getRedirectUrl();
    }

    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    public function attributes(): array
    {
        return ['pickup_street_number' => 'numero civico di ritiro', 'pickup_postal_code' => 'CAP di ritiro', 'delivery_street_number' => 'numero civico di consegna', 'delivery_postal_code' => 'CAP di consegna', 'delivery_province' => 'provincia di consegna', 'delivery_region' => 'regione di consegna', 'package_type' => 'caratteristiche del pacco', 'package_description' => 'descrizione delle caratteristiche'];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ($this->locationErrors as $field => $messages) {
                foreach ($messages as $message) {
                    $validator->errors()->add($field, $message);
                }
            }
            if ($this->collectsGoodsPayment() && $this->input('goods_payment') === GoodsPayment::CashOnDelivery->value) {
                if (($this->input('shipping_type') ?? 'regional') === 'external') {
                    $validator->errors()->add('goods_payment', 'Il pagamento alla consegna non è disponibile per le spedizioni fuori regione.');
                }
                // Il destinatario paga il valore della merce: con valore zero il pagamento alla consegna non ha senso.
                if (is_string($this->input('parcel_value')) && preg_match('/^0+(?:[.,]0{1,2})?$/D', $this->input('parcel_value'))) {
                    $validator->errors()->add('parcel_value', 'Con il pagamento alla consegna indica il valore della merce che il destinatario deve pagare.');
                }
            }
            if ($validator->errors()->hasAny(['pickup_date', 'pickup_from', 'pickup_to'])) {
                return;
            }
            try {
                app(BookingRules::class)->validate($this->all(), $this->route('order'), $this->pickupLeadMinutes());
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        }];
    }

    protected function pickupLeadMinutes(): int
    {
        return 0;
    }

    public function messages(): array
    {
        return ['parcel_value.required' => 'Inserisci il valore del pacco, anche se è zero.', 'parcel_value.regex' => 'Inserisci un importo non negativo con al massimo due decimali.',
            'goods_payment.required' => 'Indica se la merce è già stata pagata.', 'goods_payment.enum' => 'Scegli una delle due risposte: merce già pagata oppure pagamento alla consegna.'];
    }

    /**
     * «La merce è già stata pagata?»: solo con la funzione attiva e, in modifica, sugli ordini creati con questa funzione.
     * Negli altri casi il campo è ignorato e l'ordine resta com'è.
     */
    protected function collectsGoodsPayment(): bool
    {
        $order = $this->route('order');

        return GoodsPayment::enabled() && ! ($order instanceof Order && $order->goods_payment === null);
    }

    /** @return array<string, mixed> */
    private function goodsPaymentRules(): array
    {
        if (! $this->collectsGoodsPayment()) {
            return ['goods_payment' => ['exclude'], 'cod_amount' => ['exclude'], 'shipping_payer' => ['exclude']];
        }

        // Una sola scelta del mittente: chi paga la spedizione e l'importo della merce li ricava il server, mai il browser.
        return ['goods_payment' => ['required', Rule::enum(GoodsPayment::class)], 'cod_amount' => ['exclude'], 'shipping_payer' => ['exclude']];
    }

    public function rules(): array
    {
        return [...CustomerIdentity::rules(), ...$this->goodsPaymentRules(),
            'checkout_token' => ['nullable', 'string', 'max:30000'],
            'shipping_type' => ['sometimes', 'required', 'in:regional,external'],
            'delivery_region' => ['required', 'string', 'max:100', ...TextFields::address()],
            'delivery_province' => ['required', 'string', 'max:100', ...TextFields::address()],
            'weight_kg' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'max_dimension_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'delivery_zone' => ['nullable', 'string', 'max:100', ...TextFields::address()],
            'pickup_street_number' => ['required', 'string', 'max:20', ...TextFields::address()], 'pickup_postal_code' => ['required', 'regex:/^[0-9]{5}$/D'],
            'delivery_street_number' => ['required', 'string', 'max:20', ...TextFields::address()], 'delivery_postal_code' => ['required', 'regex:/^[0-9]{5}$/D'],
            'package_type' => ['required', 'in:standard,fragile,other'], 'package_description' => ['required_if:package_type,other', 'nullable', 'string', 'max:255', ...TextFields::description()],
            'customer_id' => ['nullable', Rule::exists('users', 'slug')->where('role', 'customer')->where('is_active', true), 'uuid'],
            'packages' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:100', 'size:'.$this->integer('parcel_count')],
            'packages.*' => ['required', 'array:weight_kg,length_cm,width_cm,height_cm'],
            'packages.*.weight_kg' => ['required', 'numeric', 'min:0.01', 'max:1000'],
            'packages.*.length_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'packages.*.width_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'packages.*.height_cm' => ['required', 'numeric', 'min:1', 'max:500'],
            'parcel_value' => ['required', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'],
            'store_name' => ['required', 'string', 'max:150', ...TextFields::identity()], 'contact_email' => ['nullable', 'email', 'max:255'],
            'recipient_name' => ['required', 'string', 'max:150', ...TextFields::identity()], 'recipient_phone' => ['required', 'string', 'max:30', new ValidPhoneNumber],
            'pickup_address' => ['required', 'string', 'max:255', ...TextFields::address()], 'pickup_city' => ['required', 'string', 'max:100', ...TextFields::address()],
            'delivery_address' => ['required', 'string', 'max:255', ...TextFields::address()], 'delivery_city' => ['required', 'string', 'max:100', ...TextFields::address()],
            'pickup_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.(app(BookingRules::class)->unchanged($this->all(), $this->route('order')) ? $this->route('order')->pickup_date->toDateString() : now('Europe/Rome')->toDateString())],
            'pickup_from' => ['required', 'date_format:H:i'], 'pickup_to' => ['required', 'date_format:H:i', 'after:pickup_from'],
            'delivery_window' => ['exclude'], 'parcel_count' => ['required', 'integer', 'between:1,100'],
            'category' => ['required', Rule::in(array_keys(OrderContent::Categories))],
            'content_description' => ['required_if:category,custom', 'nullable', 'string', 'max:255', ...TextFields::description()],
            'urgency' => ['required', Rule::in(['standard', 'urgent'])], 'notes' => ['nullable', 'string', 'max:2000', ...TextFields::description(multiline: true)],
        ];
    }
}
