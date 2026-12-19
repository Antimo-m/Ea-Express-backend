<?php

return [
    /*
     * Merce già pagata o da pagare alla consegna, chi paga la spedizione e, nelle fasi successive, anticipi e
     * registro della merce. Vale solo per gli ordini creati da questo momento in poi e richiede LOGISTICS_SPLIT_FLOW.
     * Resta spento in produzione fino all'autorizzazione esplicita.
     */
    'goods_flow' => (bool) env('FINANCE_GOODS_FLOW', false),
];
