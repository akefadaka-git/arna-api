<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\ModelTransportContract;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class UnavailableModelTransport implements ModelTransportContract
{
    public function complete(array $messages, array $options = []): array
    {
        throw new ServiceUnavailableHttpException(
            null,
            'ARNA AI model transport is unavailable; no provider is configured.'
        );
    }
}
