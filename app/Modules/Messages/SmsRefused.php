<?php

namespace App\Modules\Messages;

use RuntimeException;

/** The sender read the message and said no: it surely did not go. */
final class SmsRefused extends RuntimeException {}
