<?php

declare(strict_types=1);
// Portions Copyright © 2026 Hitmux LLC.

namespace TuraIDC\Plugins\Gateways\AliPay\Controller;

use Illuminate\Http\Response;
use TuraIDC\Plugins\Gateways\AliPay\AliPayPlugin;

class IndexController
{
    public function __construct(
        private readonly AliPayPlugin $plugin,
    ) {}

    public function notifyHandle(array $payload): bool
    {
        $result = $this->plugin->execute([
            'action' => 'payment.verify_notify',
            'payload' => $payload,
        ]);

        return (bool) ($result['data']['verified'] ?? false);
    }

    public function returnHandle(array $payload): bool
    {
        return $this->notifyHandle($payload);
    }

    public function buildNotifyResponse(bool $success): Response
    {
        return new Response($success ? 'success' : 'fail', 200, [
            'Content-Type' => 'text/plain',
        ]);
    }
}
