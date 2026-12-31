<?php

declare(strict_types=1);

namespace App\Plugins\UblPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Plugins\UblPlugin\Libraries\Mailer;
use App\Plugins\UblPlugin\Libraries\SaleData;
use App\Plugins\UblPlugin\Libraries\UblGenerator;
use App\Plugins\UblPlugin\UblPlugin;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * Serves the Peppol UBL invoice for a sale: a download endpoint and an email
 * endpoint, both injected from the sale invoice view.
 */
class UblController extends Secure_Controller
{
    private readonly UblPlugin $plugin;

    public function __construct()
    {
        parent::__construct('sales');

        $plugin = service('pluginManager')->getPlugin('ubl');

        if (! $plugin instanceof UblPlugin || ! $plugin->isEnabled()) {
            throw PageNotFoundException::forPageNotFound();
        }

        $this->plugin = $plugin;
    }

    public function getUbl(int $saleId): ResponseInterface
    {
        $saleData = (new SaleData())->build($saleId);

        if ($saleData === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        $customer = $saleData['customer_object'] ?? null;
        if (! is_object($customer)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $xml      = (new UblGenerator())->generate($saleData);
        $filename = 'invoice-' . $this->sanitizeFilename((string) $saleData['invoice_number']) . '.xml';

        return $this->response
            ->setHeader('Content-Type', 'application/xml; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($xml);
    }

    public function postEmail(int $saleId): ResponseInterface
    {
        $saleData = (new SaleData())->build($saleId);

        if ($saleData === null) {
            return $this->jsonResponse(false, lang('UblPlugin.sale_not_found'), $saleId, 404);
        }

        $customer = $saleData['customer_object'] ?? null;
        if (! is_object($customer)) {
            return $this->jsonResponse(false, lang('UblPlugin.no_customer'), $saleId);
        }

        $email = (string) ($customer->email ?? '');

        if ($email === '') {
            return $this->jsonResponse(false, lang('UblPlugin.no_email'), $saleId);
        }

        $format      = (string) $this->plugin->getSetting('invoice_format', 'both');
        $attachments = [];
        $tempFiles   = [];

        try {
            if ($format === 'pdf_only' || $format === 'both') {
                $pdfPath = $this->generatePdf($saleData);

                if ($pdfPath === null) {
                    return $this->jsonResponse(false, lang('UblPlugin.generate_failed'), $saleId);
                }

                $tempFiles[] = $pdfPath;
                $attachments[] = [
                    'path' => $pdfPath,
                    'name' => 'invoice-' . $this->sanitizeFilename((string) $saleData['invoice_number']) . '.pdf',
                ];
            }

            if ($format === 'ubl_only' || $format === 'both') {
                $xmlPath = $this->generateUbl($saleData);

                if ($xmlPath === null) {
                    return $this->jsonResponse(false, lang('UblPlugin.generate_failed'), $saleId);
                }

                $tempFiles[] = $xmlPath;
                $attachments[] = [
                    'path' => $xmlPath,
                    'name' => 'invoice-' . $this->sanitizeFilename((string) $saleData['invoice_number']) . '.xml',
                ];
            }

            $mailer = new Mailer();
            $sent   = $mailer->send(
                $email,
                lang('Sales.invoice') . ' ' . $saleData['invoice_number'],
                lang('UblPlugin.email_body'),
                $attachments
            );
        } finally {
            foreach ($tempFiles as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        return $this->jsonResponse($sent, lang($sent ? 'UblPlugin.email_sent' : 'UblPlugin.email_unsent') . ' ' . $email, $saleId);
    }

    private function generatePdf(array $saleData): ?string
    {
        $html = Services::renderer()->setData($saleData)->render('sales/invoice_email', $saleData);

        helper(['dompdf', 'file']);

        $path = tempnam(sys_get_temp_dir(), 'ubl_pdf_');

        if ($path === false || file_put_contents($path, create_pdf($html)) === false) {
            if ($path !== false && is_file($path)) {
                unlink($path);
            }

            return null;
        }

        return $path;
    }

    private function generateUbl(array $saleData): ?string
    {
        $xml = (new UblGenerator())->generate($saleData);

        $path = tempnam(sys_get_temp_dir(), 'ubl_xml_');

        if ($path === false || file_put_contents($path, $xml) === false) {
            if ($path !== false && is_file($path)) {
                unlink($path);
            }

            return null;
        }

        return $path;
    }

    private function jsonResponse(bool $success, string $message, int $saleId, int $statusCode = 200): ResponseInterface
    {
        $response = $this->response->setJSON([
            'success' => $success,
            'message' => $message,
            'id'      => $saleId,
        ]);

        if ($statusCode !== 200) {
            $response->setStatusCode($statusCode);
        }

        return $response;
    }

    private function sanitizeFilename(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '', $name);

        return $name === '' ? 'invoice' : $name;
    }
}