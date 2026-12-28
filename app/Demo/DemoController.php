<?php

declare(strict_types=1);

namespace App\Demo;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

final readonly class DemoController
{
    public function __construct(private Stage $stage) {}

    public function page(): View
    {
        return view('demo');
    }

    /** @return array<string, mixed> */
    public function state(int $reader = 0): array
    {
        return $this->stage->state($reader);
    }

    /** @return array<string, mixed> */
    public function compare(int $reader): array
    {
        return $this->stage->compare($reader);
    }

    public function kill(): Response
    {
        $this->stage->orderKill();

        return new Response(status: 204);
    }
}
