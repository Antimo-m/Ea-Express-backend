<?php

namespace App\Support;

use RuntimeException;

/** Una coda non elabora job da troppo tempo: worker fermo, scheduler fermo o coda intasata. */
class QueueHeartbeatStale extends RuntimeException {}
