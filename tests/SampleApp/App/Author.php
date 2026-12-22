<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Contracts\Auth\Factory;

/** Per-request, and built with another per-request service inside. */
class Author
{
    public string $prefix = '';

    /** @var list<string>|null */
    public ?array $titles = null;

    /** @var list<string> */
    private array $items = [];

    public function __construct(private readonly Factory $auth)
    {
    }

    public function add(string $item): void
    {
        $this->items[] = $item;
    }

    public function items(): string
    {
        return implode(',', $this->items);
    }

    public function name(): string
    {
        return $this->prefix.($this->auth->guard()->user()?->name ?? 'nobody');
    }
}
