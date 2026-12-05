<?php

declare(strict_types=1);

namespace Cityrova\Workers\Jobs;

interface Job
{
    public function handle(array $payload): void;
}
