<?php

namespace App\Rules;

use App\Models\Order;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Riferimento di una spedizione: il codice visibile (EA-…) oppure l'identificativo pubblico.
 * Il valore arriva già normalizzato con Order::normalizeCode().
 */
class OrderReference implements ValidationRule
{
    public const Example = 'EA-01M885W2P4N4EK4YD6BSGQVRYQ';

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || (! Str::isUuid($value) && preg_match('/^EA-[0-9A-Z]{26}$/', $value) !== 1)) {
            $fail('Inserisci il codice della spedizione, ad esempio '.self::Example.'.');

            return;
        }

        if (! Order::findByCode($value)) {
            $fail('Nessuna spedizione corrisponde al codice '.$value.'.');
        }
    }
}
