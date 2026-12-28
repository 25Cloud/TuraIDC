<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Unit;

use App\Constants\ProductType;
use App\Http\Controllers\Client\V2\TicketWorkflowController;
use App\Http\Requests\Client\V2\Ticket\ReplyRequest;
use App\Http\Requests\Client\V2\Ticket\StoreRequest;
use App\Http\Requests\Client\V2\Ticket\UploadImageRequest;
use App\Http\Resources\Admin\V2\AdminLogSummaryResource;
use App\Models\Ticket;
use App\Services\ProductCatalog\CpuModelCatalogService;
use App\Services\ProductCatalog\InstanceSpecCatalogService;
use App\Services\ProductCatalog\ProductSiteService;
use App\Services\Ticket\TicketService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Mockery;
use ReflectionProperty;
use Tests\TestCase;
use TuraIDC\Plugins\Gateways\AliPay\AliPayPlugin;
use TuraIDC\Plugins\Gateways\AliPay\Controller\IndexController as AliPayIndexController;

class RuntimeBugFixesRegressionTest extends TestCase
{
    public function test_admin_log_summary_resource_preserves_primary_key_id_without_masking(): void
    {
        $resource = new AdminLogSummaryResource([
            'channel' => 'operation',
            'row' => [
                'id' => '13800138000',
                'action' => 'login',
                'message' => 'contact 13800138000',
            ],
        ]);

        $payload = $resource->toArray(Request::create('/api/v2/admin/logs', 'GET'));

        $this->assertSame('13800138000', $payload['id']);
    }

    public function test_product_site_service_site_catalog_returns_eloquent_collection_when_all_types_hidden(): void
    {
        $property = new ReflectionProperty(ProductType::class, 'cachedItems');
        $previous = $property->getValue();
        $property->setValue(null, [
            [
                'internal_id' => 1,
                'value' => ProductType::VPS,
                'label' => '云服务器',
                'icon' => 'Platform',
                'is_builtin' => true,
                'is_hidden' => true,
                'product_type' => ProductType::CLOUD_SERVER,
            ],
        ]);

        try {
            $service = new ProductSiteService(
                Mockery::mock(CpuModelCatalogService::class),
                Mockery::mock(InstanceSpecCatalogService::class),
            );

            $catalog = $service->siteCatalog();

            $this->assertInstanceOf(EloquentCollection::class, $catalog);
            $this->assertCount(0, $catalog);
        } finally {
            $property->setValue(null, $previous);
        }
    }

    public function test_alipay_index_controller_delegates_notify_verification_and_builds_plain_response(): void
    {
        require_once base_path('plugins/gateways/ali_pay/lib/AlipayService.php');
        require_once base_path('plugins/gateways/ali_pay/AliPayPlugin.php');
        require_once base_path('plugins/gateways/ali_pay/controller/IndexController.php');

        $plugin = Mockery::mock(AliPayPlugin::class);
        $payload = ['out_trade_no' => 'PAY-1', 'trade_status' => 'TRADE_SUCCESS'];

        $plugin->shouldReceive('execute')
            ->twice()
            ->with([
                'action' => 'payment.verify_notify',
                'payload' => $payload,
            ])
            ->andReturn(
                ['success' => true, 'data' => ['verified' => true]],
                ['success' => true, 'data' => ['verified' => false]],
            );

        $controller = new AliPayIndexController($plugin);

        $this->assertTrue($controller->notifyHandle($payload));
        $this->assertFalse($controller->returnHandle($payload));

        $successResponse = $controller->buildNotifyResponse(true);
        $this->assertSame(200, $successResponse->getStatusCode());
        $this->assertSame('success', $successResponse->getContent());
        $this->assertSame('text/plain', $successResponse->headers->get('Content-Type'));

        $failResponse = $controller->buildNotifyResponse(false);
        $this->assertSame(200, $failResponse->getStatusCode());
        $this->assertSame('fail', $failResponse->getContent());
        $this->assertSame('text/plain', $failResponse->headers->get('Content-Type'));
    }

    public function test_ticket_workflow_controller_casts_user_id_and_quote_reply_id_to_int(): void
    {
        $user = (object) ['id' => '42'];
        $ticket = new Ticket;
        $file = UploadedFile::fake()->image('proof.png');

        $isInt42 = Mockery::on(static fn (mixed $value): bool => $value === 42);
        $isInt99 = Mockery::on(static fn (mixed $value): bool => $value === 99);

        $ticketService = Mockery::mock(TicketService::class);
        $ticketService->shouldReceive('create')
            ->once()
            ->with($isInt42, ['title' => 'Need help'])
            ->andReturn($ticket);
        $ticketService->shouldReceive('uploadImage')
            ->once()
            ->with($isInt42, 'client', $file)
            ->andReturn(['path' => 'tickets/proof.png']);
        $ticketService->shouldReceive('clientTicket')
            ->once()
            ->with($isInt42, 7)
            ->andReturn($ticket);
        $ticketService->shouldReceive('clientReply')
            ->once()
            ->with($ticket, $isInt42, 'hello', [], $isInt99)
            ->andReturn(['id' => 100]);

        $controller = new TicketWorkflowController($ticketService);

        $storeRequest = Mockery::mock(StoreRequest::class);
        $storeRequest->shouldReceive('validated')->once()->andReturn(['title' => 'Need help']);
        $storeRequest->shouldReceive('user')->once()->andReturn($user);
        $this->assertSame(200, $controller->store($storeRequest)->getStatusCode());

        $uploadRequest = Mockery::mock(UploadImageRequest::class);
        $uploadRequest->shouldReceive('validated')->once()->andReturn(['file' => $file]);
        $uploadRequest->shouldReceive('user')->once()->andReturn($user);
        $this->assertSame(200, $controller->uploadImage($uploadRequest)->getStatusCode());

        $replyRequest = Mockery::mock(ReplyRequest::class);
        $replyRequest->shouldReceive('validated')->once()->andReturn([
            'content' => 'hello',
            'attachments' => [],
            'quote_reply_id' => '99',
        ]);
        $replyRequest->shouldReceive('user')->twice()->andReturn($user);
        $this->assertSame(200, $controller->reply($replyRequest, 7)->getStatusCode());
    }
}
