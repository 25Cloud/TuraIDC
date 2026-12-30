<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\NotificationTemplate;
use App\Models\Setting;
use App\Services\Integrations\Plugins\IntegrationDriverBindingResolver;
use App\Services\Sms\Contracts\SmsDriver;
use App\Services\Sms\Data\SmsMessageRequest;
use App\Services\Sms\Data\SmsSendRequest;
use App\Services\Sms\Data\SmsSendResult;
use App\Services\Sms\SmsDriverManager;
use App\Services\System\SmsService;
use App\Support\SmsTemplateCatalog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 系统通知经 SmsService 发出时，必须把渲染用的变量表交给驱动（options.template_params），
 * 否则按「服务商模板 ID + 变量」发送的插件（BTR、阿里云）拿不到变量。
 */
class SmsServiceTemplateParamsTest extends TestCase
{
    use DatabaseTransactions;

    private SmsTemplateParamsSpyDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = new SmsTemplateParamsSpyDriver;
        Setting::setValue('notification', 'sms_enabled', '1');
    }

    protected function tearDown(): void
    {
        Setting::forgetAllCachedGroups();

        parent::tearDown();
    }

    public function test_template_variables_are_handed_to_the_driver(): void
    {
        $code = $this->createTemplate('账单 {{invoice_no}} 金额 {{amount}} 元，{{site_name}}', 'BTR-77');

        $this->service()->sendTemplateSms('13800138000', $code, [
            'invoice_no' => 'INV-9',
            'amount' => 12.5,
            'note' => null,
        ]);

        $request = $this->driver->lastMessage;
        $this->assertInstanceOf(SmsMessageRequest::class, $request);
        $this->assertSame('13800138000', $request->phone);
        $this->assertSame('BTR-77', $request->templateCode);
        $this->assertSame('BTR-77', $request->option('provider_template_id'));
        $this->assertSame($code, $request->option('business_template_code'));

        $params = $request->option('template_params');
        $this->assertIsArray($params);
        // 全部是字符串：数字被转成字符串，null 变成空串
        $this->assertSame('INV-9', $params['invoice_no']);
        $this->assertSame('12.5', $params['amount']);
        $this->assertSame('', $params['note']);
        $this->assertArrayHasKey('site_name', $params);
        foreach ($params as $value) {
            $this->assertIsString($value);
        }

        // 渲染后的文本仍然照旧传给驱动
        $this->assertStringContainsString('账单 INV-9 金额 12.5 元', $request->content);
    }

    public function test_provider_template_id_falls_back_to_system_code_and_params_are_still_passed(): void
    {
        $code = $this->createTemplate('账单 {{invoice_no}}', null);

        $this->service()->sendTemplateSms('13800138000', $code, ['invoice_no' => 'INV-1']);

        $request = $this->driver->lastMessage;
        $this->assertInstanceOf(SmsMessageRequest::class, $request);
        $this->assertSame($code, $request->templateCode);
        $this->assertSame($code, $request->option('business_template_code'));
        $this->assertSame('INV-1', $request->option('template_params')['invoice_no']);
    }

    public function test_verify_code_for_non_aliyun_driver_carries_code_in_template_params(): void
    {
        NotificationTemplate::query()->updateOrCreate(
            ['channel' => 'sms', 'code' => SmsTemplateCatalog::TEMPLATE_VERIFY_CODE],
            [
                'name' => '验证码短信',
                'audience' => 'client',
                'content' => '您的验证码为{{code}}，请在{{expire_minutes}}分钟内填写。',
                'variables_json' => ['code', 'min', 'expire_minutes'],
                'provider_variables_json' => [],
                'provider_template_id' => 'BTR-VERIFY',
                'is_enabled' => true,
                'is_custom' => false,
                'sort_order' => 0,
            ]
        );

        $this->service()->sendVerifyCode('13800138000', '482916');

        $request = $this->driver->lastMessage;
        $this->assertInstanceOf(SmsMessageRequest::class, $request);
        $this->assertSame('BTR-VERIFY', $request->templateCode);
        $params = $request->option('template_params');
        $this->assertSame('482916', $params['code']);
        $this->assertSame('5', $params['min']);
        $this->assertSame('5', $params['expire_minutes']);
        $this->assertStringContainsString('482916', $request->content);
    }

    private function service(): SmsService
    {
        $resolver = new class extends IntegrationDriverBindingResolver
        {
            public function __construct() {}

            public function smsDriverKey(): string
            {
                return 'spy';
            }
        };

        $manager = new SmsDriverManager([$this->driver], $resolver);

        return new SmsService($manager);
    }

    private function createTemplate(string $content, ?string $providerTemplateId): string
    {
        $code = 'btr_test_'.bin2hex(random_bytes(4));

        NotificationTemplate::query()->create([
            'channel' => 'sms',
            'code' => $code,
            'name' => '测试模板 '.$code,
            'audience' => 'client',
            'content' => $content,
            'variables_json' => ['code', 'invoice_no', 'amount'],
            'provider_variables_json' => [],
            'provider_template_id' => $providerTemplateId,
            'is_enabled' => true,
            'is_custom' => false,
            'sort_order' => 0,
        ]);

        return $code;
    }
}

/**
 * 记录最近一次 sendMessage 请求的假驱动。
 */
final class SmsTemplateParamsSpyDriver implements SmsDriver
{
    public ?SmsMessageRequest $lastMessage = null;

    public function key(): string
    {
        return 'spy';
    }

    public function label(): string
    {
        return 'Spy';
    }

    public function sendMessage(SmsMessageRequest $request): SmsSendResult
    {
        $this->lastMessage = $request;

        return new SmsSendResult(status: 'success', requestId: 'spy-1', templateCode: $request->templateCode);
    }

    public function sendVerifyCode(SmsSendRequest $request): SmsSendResult
    {
        throw new \LogicException('非阿里云驱动的验证码应经 sendMessage 发出，不应调用 sendVerifyCode');
    }
}
