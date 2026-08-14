<?php

namespace App\Exceptions;

use RuntimeException;

class EmailDeliveryNotConfiguredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A real email transport has not been configured.');
    }
}
