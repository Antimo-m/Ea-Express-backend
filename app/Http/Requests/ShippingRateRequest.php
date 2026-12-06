<?php

namespace App\Http\Requests;

use App\Support\TextFields;
use App\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

class ShippingRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === UserRole::Admin;
    }

    public function messages(): array
    {
        return [
            'postal_code.regex' => 'Il CAP deve contenere 5 cifre.',
            'postal_codes.*.regex' => 'Ogni CAP deve contenere 5 cifre.',
            'postal_codes.*.distinct' => 'Lo stesso CAP è stato inserito più volte.',
            'price.required' => 'Inserisci il costo della spedizione.',
            'price.regex' => 'Inserisci un importo non negativo con al massimo due decimali.',
        ];
    }

    /** Nomi dei campi come appaiono nel form del listino, usati nei messaggi di errore. */
    public function attributes(): array
    {
        return [
            'shipping_type' => 'servizio', 'carrier_name' => 'vettore previsto', 'carrier_cost' => 'costo vettore previsto',
            'max_weight_kg' => 'peso massimo', 'max_dimension_cm' => 'dimensione massima',
            'delivery_days_min' => 'giorni lavorativi minimi', 'delivery_days_max' => 'giorni lavorativi massimi',
            'city' => 'comune', 'area' => 'area', 'zone' => 'zona / frazione', 'street' => 'via', 'postal_code' => 'CAP', 'postal_codes' => 'CAP', 'postal_codes.*' => 'CAP',
            'price' => 'costo spedizione', 'delivery_time' => 'tempi di consegna', 'source_reference' => 'riferimento del listino', 'active' => 'stato della tariffa',
        ];
    }

    public function rules(): array
    {
        return ['shipping_type' => ['sometimes', 'required', 'in:regional,external'], 'carrier_name' => ['nullable', 'string', 'max:100', ...TextFields::address()], 'carrier_cost' => ['nullable', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'], 'max_weight_kg' => ['nullable', 'numeric', 'min:0.01', 'max:10000'], 'max_dimension_cm' => ['nullable', 'numeric', 'min:1', 'max:500'], 'delivery_days_min' => ['nullable', 'integer', 'min:1', 'max:365'], 'delivery_days_max' => ['required_with:delivery_days_min', 'nullable', 'integer', Rule::when(fn (Fluent $input): bool => self::comparableDays($input->get('delivery_days_min')) && self::comparableDays($input->get('delivery_days_max')), ['gte:delivery_days_min']), 'max:365'], 'city' => [Rule::requiredIf($this->input('shipping_type') !== 'external'), 'nullable', 'string', 'max:100', ...TextFields::address()], 'area' => ['nullable', 'string', 'max:100', ...TextFields::address()], 'zone' => ['nullable', 'string', 'max:100', ...TextFields::address()], 'street' => ['nullable', 'string', 'max:255', ...TextFields::address()], 'postal_code' => ['nullable', 'regex:/^[0-9]{5}$/D'], 'postal_codes' => ['sometimes', 'nullable', 'array', 'list', 'max:100'], 'postal_codes.*' => ['required', 'string', 'distinct', 'regex:/^[0-9]{5}$/D'], 'price' => ['required', 'regex:/^\d{1,6}(?:[.,]\d{1,2})?$/D'], 'delivery_time' => ['nullable', 'string', 'max:100', ...TextFields::address()], 'source_reference' => ['sometimes', 'required', 'string', 'max:255', ...TextFields::address()], 'active' => ['required', 'boolean']];
    }

    /**
     * gte confronta i due campi con aritmetica a precisione arbitraria: con decimali o notazione scientifica Laravel 13.45
     * interrompe il calcolo con MathException (risposta 500). Quei valori sono già respinti da `integer`, quindi saltare
     * il confronto non cambia l'esito e la risposta resta un 422.
     */
    private static function comparableDays(mixed $value): bool
    {
        return ! is_numeric($value) || filter_var($value, FILTER_VALIDATE_INT) !== false;
    }
}
