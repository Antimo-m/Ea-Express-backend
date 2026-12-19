<?php

namespace App\Http\Requests;

use App\Models\Order;
use App\Rules\OrderReference;
use App\Rules\PlainText;
use App\Support\TextFields;
use App\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PendingAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    /**
     * Il riferimento ordine accetta il codice visibile (EA-…, maiuscole, minuscole e spazi indifferenti) o l'identificativo
     * pubblico: una spedizione trovata viene ricondotta al suo identificativo pubblico, come il resto dei riferimenti.
     */
    protected function prepareForValidation(): void
    {
        if (! is_string($this->input('order_id'))) {
            return;
        }
        $code = Order::normalizeCode($this->input('order_id'));
        $order = $code !== '' && strlen($code) <= 64 ? Order::findByCode($code) : null;
        $this->merge(['order_id' => $code === '' ? null : ($order?->slug ?? $code)]);
    }

    public function rules(): array
    {
        return ['state' => ['prohibited'], 'subject' => ['required', 'string', 'max:150', ...TextFields::address()], 'direction' => ['required', 'in:incoming,outgoing'], 'description' => ['required', 'string', 'max:500', new PlainText], 'amount' => ['required', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'], 'customer_id' => ['required', 'uuid', Rule::exists('users', 'slug')->where('role', 'customer')], 'order_id' => ['bail', 'nullable', 'string', 'max:64', new OrderReference], 'occurred_on' => ['required', 'date_format:Y-m-d'], 'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:occurred_on'], 'notes' => ['nullable', 'string', 'max:4000', new PlainText(multiline: true)]];
    }
}
