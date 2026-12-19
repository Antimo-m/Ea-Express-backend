<?php

namespace App\Http\Requests;

use App\GoodsPickupMode;
use App\OrderStatus;
use App\Support\OperationalAssignees;
use App\Support\TextFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('order'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->boolean('same_rider') && $this->route('order')->usesLogistics()) {
            $this->merge(['delivery_rider_id' => $this->input('pickup_rider_id')]);
        }
        if (is_string($this->input('note'))) {
            $this->merge(['note' => trim($this->input('note'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...$this->assignmentRules(),
            ...$this->cancellationRules(),
            'status' => ['required', Rule::enum(OrderStatus::class)], 'version' => ['required', 'integer', 'min:1'],
            'note' => ['required_if:status,rejected,cancelled,delivery_issue,delivery_attempted,rescheduled', 'nullable', 'string', Rule::when($this->input('status') === OrderStatus::Cancelled->value, ['min:5']), 'max:2000', ...TextFields::description(multiline: true)],
            'public_note' => ['nullable', 'string', 'max:500', ...TextFields::description()],
            'price' => [Rule::requiredIf(fn () => $this->input('status') === 'accepted' && $this->route('order')->pricing_version !== 1), 'nullable', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'],
            'cod_confirmation' => ['exclude_unless:status,accepted', 'nullable', 'integer', 'min:1'],
            'goods_pickup' => ['exclude_unless:status,picked_up', 'nullable', Rule::enum(GoodsPickupMode::class)],
            'estimated_at' => ['prohibited_unless:status,rescheduled', 'required_if:status,rescheduled', 'nullable', 'date_format:Y-m-d\TH:i', 'after:'.now('Europe/Rome')->format('Y-m-d H:i:s')],
        ];
    }

    /** @return array<string, mixed> */
    private function assignmentRules(): array
    {
        $assignee = app(OperationalAssignees::class)->rule($this->user());

        return $this->route('order')->usesLogistics()
            ? ['pickup_rider_id' => ['exclude_unless:status,accepted', 'required', 'uuid', $assignee], 'delivery_rider_id' => ['exclude_unless:status,accepted', 'nullable', 'uuid', $assignee]]
            : ['rider_id' => ['exclude_unless:status,accepted', 'required', 'uuid', $assignee]];
    }

    /**
     * Nel nuovo flusso, dopo il ritiro, l'Admin indica chi ha causato l'annullamento: solo se è il destinatario, e solo
     * dopo averlo verificato, viene registrata una segnalazione.
     *
     * @return array<string, mixed>
     */
    private function cancellationRules(): array
    {
        $order = $this->route('order');
        if (! $order->usesLogistics()) {
            return ['cancellation_reason' => ['exclude_unless:status,cancelled', 'sometimes', 'required', 'in:other,recipient_absent']];
        }

        return [
            'cancellation_reason' => ['exclude_unless:status,cancelled', ...($order->picked_up_at ? ['required', 'in:store,recipient,other'] : ['sometimes', 'required', 'in:store,other'])],
            'recipient_verified' => ['exclude_unless:cancellation_reason,recipient', 'accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['pickup_rider_id.required' => 'Il Rider di ritiro è obbligatorio.', 'cancellation_reason.required' => 'Indica chi ha causato l’annullamento.', 'recipient_verified.accepted' => 'Conferma di avere verificato che l’annullamento dipende dal destinatario.', 'note.min' => 'Indica il motivo dell’annullamento (almeno :min caratteri).', 'note.required_if' => 'Indica il motivo dell’operazione.'];
    }
}
