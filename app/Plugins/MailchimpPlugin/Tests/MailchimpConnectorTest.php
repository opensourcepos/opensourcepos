<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Plugins\MailchimpPlugin\Libraries\MailchimpConnector;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionMethod;
use ReflectionProperty;

final class MailchimpConnectorTest extends CIUnitTestCase
{
    private function endpointOf(MailchimpConnector $connector): string
    {
        return (new ReflectionProperty(MailchimpConnector::class, 'apiEndpoint'))->getValue($connector);
    }

    /**
     * @param array<string, int|string> $args
     */
    private function urlFor(MailchimpConnector $connector, string $method, string $verb, array $args = []): string
    {
        return (new ReflectionMethod(MailchimpConnector::class, 'buildRequestUrl'))->invoke($connector, $method, $verb, $args);
    }

    public function testConstruct_TakesDatacenterFromApiKeySuffix(): void
    {
        $connector = new MailchimpConnector('0123456789abcdef-us19');

        $this->assertSame('https://us19.api.mailchimp.com/3.0/', $this->endpointOf($connector));
    }

    public function testConstruct_LeavesTemplateWhenKeyHasNoDatacenter(): void
    {
        $connector = new MailchimpConnector('keywithoutdatacenter');

        $this->assertSame('https://<dc>.api.mailchimp.com/3.0/', $this->endpointOf($connector));
    }

    public function testConstruct_LeavesTemplateWhenKeyIsEmpty(): void
    {
        $this->assertSame('https://<dc>.api.mailchimp.com/3.0/', $this->endpointOf(new MailchimpConnector('')));
    }

    public function testCall_ReturnsFalseWithoutApiKey(): void
    {
        $connector = new MailchimpConnector('');

        $this->assertFalse($connector->call('/lists', 'GET'));
    }

    public function testBuildRequestUrl_AppendsQueryStringForGet(): void
    {
        $connector = new MailchimpConnector('key-us2');

        $url = $this->urlFor($connector, 'lists', 'GET', ['count' => 5, 'fields' => 'lists.id']);

        $this->assertSame('https://us2.api.mailchimp.com/3.0/lists?count=5&fields=lists.id', $url);
    }

    public function testBuildRequestUrl_OmitsQueryStringForWriteVerbs(): void
    {
        $connector = new MailchimpConnector('key-us2');

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            $this->assertSame('https://us2.api.mailchimp.com/3.0/lists/abc', $this->urlFor($connector, 'lists/abc', $verb, ['x' => 1]), $verb);
        }
    }

    public function testConstruct_RejectsDatacenterThatIsNotAMailchimpLabel(): void
    {
        foreach (['key-127.0.0.1:8080/?', 'key-evil.com', 'key-us19.evil.com', 'key-us19/x', 'key-', 'key-19', 'key-usa123'] as $apiKey) {
            $this->assertSame('https://<dc>.api.mailchimp.com/3.0/', $this->endpointOf(new MailchimpConnector($apiKey)), $apiKey);
        }
    }

    public function testConstruct_NormalizesDatacenterToLowercase(): void
    {
        $this->assertSame('https://us19.api.mailchimp.com/3.0/', $this->endpointOf(new MailchimpConnector('key-US19')));
    }

    public function testCall_ReturnsFalseWhenDatacenterIsInvalid(): void
    {
        $this->assertFalse((new MailchimpConnector('key-127.0.0.1:8080/?'))->call('/lists', 'GET'));
    }

    public function testIsUsable_RequiresKeyWithValidDatacenter(): void
    {
        $this->assertTrue((new MailchimpConnector('key-us2'))->isUsable());
        $this->assertFalse((new MailchimpConnector('keywithoutdatacenter'))->isUsable());
        $this->assertFalse((new MailchimpConnector(''))->isUsable());
    }
}
