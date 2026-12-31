<?php

declare(strict_types=1);

return [
    'plugin_name'          => 'Peppol UBL Invoice',
    'description'          => 'Generate Peppol BIS 3.0 (UBL 2.1) e-invoices for sales, with download and email support.',
    'configuration'        => 'Peppol UBL Configuration',
    'download_ubl'         => 'Download UBL',
    'email_ubl'            => 'Email Invoice',
    'email_body'           => 'Please find attached your invoice.',
    'email_sent'           => 'Invoice sent to',
    'email_unsent'         => 'Invoice could not be sent to',
    'sale_not_found'       => 'Sale not found.',
    'no_customer'          => 'The sale has no customer linked. UBL invoices require customer information.',
    'no_email'             => 'The customer has no email address on file.',
    'generate_failed'      => 'The invoice could not be generated.',
    'invoice_format'       => 'Invoice format',
    'invoice_format_help'  => 'Controls which attachment is emailed with the invoice.',
    'format_pdf_only'      => 'PDF only',
    'format_ubl_only'      => 'UBL (Peppol) only',
    'format_both'          => 'PDF and UBL',
];