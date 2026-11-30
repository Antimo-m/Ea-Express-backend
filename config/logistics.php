<?php

return [
    /*
     * Attiva il flusso con Rider di ritiro e Rider di spedizione per gli ordini creati da questo momento in poi.
     * Gli ordini già presenti conservano il flusso con cui sono stati creati, anche se il valore cambia.
     */
    'split_flow' => (bool) env('LOGISTICS_SPLIT_FLOW', false),
];
