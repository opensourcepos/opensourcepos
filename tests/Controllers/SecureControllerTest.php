<?php

declare(strict_types=1);

namespace Tests\Controllers;

use App\Controllers\Plugins;
use App\Controllers\Secure_Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Router\AutoRouterImproved;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Routing;
use ReflectionMethod;
use ReflectionNamedType;

final class SecureControllerTest extends CIUnitTestCase
{
    public function testGetConfig_IsNotDefinedOnSecureController(): void
    {
        $this->assertFalse(method_exists(Secure_Controller::class, 'getConfig'));
    }

    public function testGetConfig_IsNotAutoRoutedOnSubclassControllers(): void
    {
        $router = $this->createAutoRouter();

        $this->expectException(PageNotFoundException::class);
        $router->getRoute('home/config/company', 'get');
    }

    public function testGetConfig_PreservesPluginsConfigEndpoint(): void
    {
        $this->assertTrue(method_exists(Plugins::class, 'getConfig'));

        $method     = new ReflectionMethod(Plugins::class, 'getConfig');
        $returnType = $method->getReturnType();

        $this->assertInstanceOf(ReflectionNamedType::class, $returnType);
        $this->assertSame(ResponseInterface::class, $returnType->getName());

        $router = $this->createAutoRouter();
        [$directory, $controller, $methodName, $params] = $router->getRoute('plugins/config/mailchimp', 'get');

        $this->assertNull($directory);
        $this->assertSame('\\' . Plugins::class, $controller);
        $this->assertSame('getConfig', $methodName);
        $this->assertSame(['mailchimp'], $params);
    }

    private function createAutoRouter(): AutoRouterImproved
    {
        $routing = config(Routing::class);

        return new AutoRouterImproved(
            [],
            $routing->defaultNamespace,
            $routing->defaultController,
            $routing->defaultMethod,
            $routing->translateURIDashes,
        );
    }
}
