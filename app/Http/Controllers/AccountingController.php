<?php

namespace App\Http\Controllers;

use App\Support\Accounting\SalesMonitor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountingController extends Controller
{
    public function index(Request $request, SalesMonitor $monitor): Response
    {
        $payload = $monitor->build([
            'date' => $request->string('date')->toString() ?: null,
            'date_from' => $request->string('date_from')->toString() ?: null,
            'date_to' => $request->string('date_to')->toString() ?: null,
            'q' => $request->string('q')->toString() ?: null,
            'classification' => $request->string('classification')->toString() ?: null,
            'payment_mode' => $request->string('payment_mode')->toString() ?: null,
        ]);

        return Inertia::render('accounting/index', $payload);
    }

    public function export(Request $request, SalesMonitor $monitor): StreamedResponse
    {
        $payload = $monitor->exportRows([
            'date' => $request->string('date')->toString() ?: null,
            'date_from' => $request->string('date_from')->toString() ?: null,
            'date_to' => $request->string('date_to')->toString() ?: null,
            'q' => $request->string('q')->toString() ?: null,
            'classification' => $request->string('classification')->toString() ?: null,
            'payment_mode' => $request->string('payment_mode')->toString() ?: null,
        ]);

        $from = $payload['filters']['date_from'];
        $to = $payload['filters']['date_to'];
        $filename = "sales-{$from}_{$to}.csv";

        return response()->streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM so Excel opens Philippine characters correctly.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Reference',
                'Approved at',
                'Customer name',
                'Company',
                'Email',
                'Contact',
                'Address',
                'Ownership',
                'Classification',
                'Payment mode',
                'Payment terms',
                'Discount',
                'Net',
                'Status',
            ]);

            $totalDiscount = 0.0;
            $totalNet = 0.0;

            foreach ($payload['rows'] as $row) {
                $totalDiscount += (float) $row['discount_amount'];
                $totalNet += (float) $row['total_cost'];

                fputcsv($handle, [
                    $row['reference_no'],
                    $row['jo_approved_at'] ?? '',
                    $row['customer_name'],
                    $row['company_name'] ?? '',
                    $row['customer_email'] ?? '',
                    $row['customer_contact'] ?? '',
                    $row['customer_address'] ?? '',
                    $row['ownership_type'] ?? '',
                    $row['classification'] ?? '',
                    $row['payment_mode_label'],
                    $row['payment_terms_label'] ?? '',
                    number_format($row['discount_amount'], 2, '.', ''),
                    number_format($row['total_cost'], 2, '.', ''),
                    $row['status_label'],
                ]);
            }

            fputcsv($handle, []);
            fputcsv($handle, [
                'Total sales',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                number_format(round($totalDiscount, 2), 2, '.', ''),
                number_format(round($totalNet, 2), 2, '.', ''),
                '',
            ]);

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
