<?php

namespace App\Domain\Tenancy\Exceptions;

use LogicException;

final class CrossTenantWrite extends LogicException {}
