<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Dashboard\V2\Contracts;

use InvalidArgumentException;

final readonly class DashboardLayoutConstraints
{
    public function __construct(public int $minColumns, public int $maxColumns, public int $minRows, public int $maxRows)
    {
        if ($this->minColumns < 1 || $this->maxColumns < $this->minColumns || $this->maxColumns > 12 || $this->minRows < 1 || $this->maxRows < $this->minRows || $this->maxRows > 24) {
            throw new InvalidArgumentException('Widget layout constraints are invalid.');
        }
    }

    public function toArray(): array
    {
        return ['min_columns' => $this->minColumns, 'max_columns' => $this->maxColumns, 'min_rows' => $this->minRows, 'max_rows' => $this->maxRows];
    }
}
