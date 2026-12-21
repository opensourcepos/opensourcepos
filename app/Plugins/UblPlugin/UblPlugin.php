<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin;

use App\Libraries\Plugins\BasePlugin;
use CodeIgniter\Events\Events;

/**
 * Adds Peppol BIS 3.0 (UBL 2.1) invoice support: a download button on the sale
 * invoice view plus an email path, both self-contained in the plugin so installs
 * that do not need Peppol can simply disable it.
 */
class UblPlugin extends BasePlugin
{
    public function getPluginId(): string
    {
        return 'ubl';
    }

    public function getPluginName(): string
    {
        return 'Peppol UBL';
    }

    public function getPluginDescription(): string
    {
        return lang('UblPlugin.description');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function registerEvents(): void
    {
        Events::on('view:sales_invoice_buttons', $this->injectInvoiceButton(...));
    }

    public function install(): bool
    {
        if ($this->getSetting('invoice_format') === null) {
            $this->setSetting('invoice_format', 'both');
        }

        return true;
    }

    public function uninstall(): bool
    {
        return true;
    }

    public function getConfigView(): ?string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR . 'config';
    }

    public function getSettings(): array
    {
        return [
            'invoice_format' => $this->getSetting('invoice_format', 'both'),
        ];
    }

    public function getConfigViewData(): array
    {
        return [
            'invoiceFormats' => [
                'pdf_only' => lang('UblPlugin.format_pdf_only'),
                'ubl_only' => lang('UblPlugin.format_ubl_only'),
                'both'     => lang('UblPlugin.format_both'),
            ],
        ];
    }

    public function injectInvoiceButton(array $data): void
    {
        echo $this->renderView('invoice_button', ['saleId' => (int) ($data['saleId'] ?? 0)]);
    }
}