<?php

declare(strict_types=1);

namespace App\Plugins\MailchimpPlugin\Tests;

use App\Plugins\MailchimpPlugin\Controllers\MailchimpController;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\App;
use Config\Services;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PluginTestCase;

final class MailchimpControllerTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        Services::resetSingle('session');

        parent::tearDown();
    }

    /**
     * @param string[] $permissionIds
     */
    private function signInWithGrants(array $permissionIds): void
    {
        $grants = array_map(
            static fn (string $permissionId): array => ['permission_id' => $permissionId, 'menu_group' => 'home'],
            $permissionIds
        );

        $personId = $this->createEmployee(grants: $grants);

        $session = Services::session();
        $session->set('person_id', $personId);
        $session->set('menu_group', 'home');
    }

    /**
     * @param array<string, string> $post
     */
    private function newRequest(array $post = []): IncomingRequest
    {
        $config  = config(App::class);
        $request = new IncomingRequest($config, new SiteURI($config, 'plugins/mailchimp/checkMailchimpApiKey'), '', new UserAgent());
        $request->setMethod('POST');
        $request->setGlobal('post', $post);

        return $request;
    }

    /**
     * @param array<string, string> $post
     */
    private function checkApiKey(array $post): ResponseInterface
    {
        $config     = config(App::class);
        $controller = new MailchimpController();
        $controller->initController($this->newRequest($post), new Response($config), Services::logger());

        return $controller->postCheckMailchimpApiKey();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        return json_decode($response->getBody(), true);
    }

    public function testConstruct_RejectsEmployeeWithoutPluginsGrant(): void
    {
        $this->signInWithGrants(['sales']);

        $this->expectException(RedirectException::class);

        new MailchimpController();
    }

    public function testPostCheckMailchimpApiKey_ReportsFailureWhenApiKeyMissing(): void
    {
        $this->signInWithGrants(['plugins']);

        $body = $this->decode($this->checkApiKey([]));

        $this->assertFalse($body['success']);
        $this->assertArrayHasKey('message', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame(lang('MailchimpPlugin.key_unsuccessfully'), $body['message']);
        $this->assertArrayHasKey('lists', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame([], $body['lists']);
    }

    public function testPostCheckMailchimpApiKey_RejectsMalformedDatacenterWithoutRequest(): void
    {
        $this->signInWithGrants(['plugins']);

        $body = $this->decode($this->checkApiKey(['api_key' => 'x-127.0.0.1:8080/?']));

        $this->assertFalse($body['success']);
        $this->assertArrayHasKey('message', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame(lang('MailchimpPlugin.key_unsuccessfully'), $body['message']);
        $this->assertArrayHasKey('lists', $body, 'Existing keys are: ' . implode(', ', array_keys($body)));
        $this->assertSame([], $body['lists']);
    }
}
