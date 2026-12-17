<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Plugins\MailchimpPlugin\Libraries\MailchimpConnector;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionMethod;
use ReflectionProperty;

class MailchimpConnectorTest extends CIUnitTestCase
{
    private function endpointOf(MailchimpConnector $connector): string
    {
        return (new ReflectionProperty(MailchimpConnector::class, 'apiEndpoint'))->getValue($connector);
    }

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
}
