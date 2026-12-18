<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\AI\Services;

use MaaleArna\Arna\Core\AI\Contracts\ModelGatewayContract;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class DisabledModelGateway implements ModelGatewayContract
{
    public function generate(array $messages, array $options = []): array
    {
        throw new ServiceUnavailableHttpException(
            null,
            'ARNA AI model execution is disabled.'
        );
    }
}
