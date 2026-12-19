<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Plugins\WhatsAppPlugin\Libraries\SaleDocument;
use App\Plugins\WhatsAppPlugin\Tests\Support\WhatsAppFixtureTrait;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

final class SaleDocumentTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use WhatsAppFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpWhatsApp();
    }

    protected function tearDown(): void
    {
        $this->tearDownWhatsApp();

        parent::tearDown();
    }

    public function testSaleLocations_ReturnsNullForUnknownSale(): void
    {
        $this->assertNull((new SaleDocument())->saleLocations(999999999));
    }

    public function testRenderPdf_ReturnsNullForUnknownSale(): void
    {
        $this->assertNull((new SaleDocument())->renderPdf(999999999, 'invoice'));
    }
}
