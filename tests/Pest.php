<?php

use Tests\Concurrency\ConcurrencyTestCase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit', 'Evals');
pest()->extend(ConcurrencyTestCase::class)->in('Concurrency');
