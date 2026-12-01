<?php

namespace App\Support;

class XlsxSheet
{
    /** @var array<int, array{cells: array, style: ?string}> */
    public array $rows = [];

    public function __construct(public string $name)
    {
    }

    /** @param  string|null  $style  header | bold */
    public function row(array $cells, ?string $style = null): self
    {
        $this->rows[] = ['cells' => $cells, 'style' => $style];

        return $this;
    }
}
