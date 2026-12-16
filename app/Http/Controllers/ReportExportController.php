<?php

namespace App\Http\Controllers;

use App\Models\GeneratedReport;
use App\Services\ReportService;
use App\Services\SimpleXlsxBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Settings as PhpWordSettings;
use Carbon\Carbon;

class ReportExportController extends Controller
{
    public function __construct(private ReportService $reportService)
    {
    }

    private function authorizeReportAccess()
    {
        $user = Auth::user();
        if (!$user) {
            abort(401, 'Unauthenticated.');
        }

        if (isset($user->is_active) && !$user->is_active) {
            abort(403, 'Your account has been disabled.');
        }
        
        // Owner, admin, and manager roles have access by default
        if ($user->hasRole('owner') || $user->hasRole('admin') || $user->hasRole('manager')) {
            return;
        }
        
        // Otherwise check for specific permission
        if (!$user->hasPermission('reports.view') && !$user->hasPermission('sales.report')) {
            abort(403, 'You do not have permission to export reports.');
        }
    }

    /**
     * Export a stored generated report as PDF, Word, or Excel
     */
    public function exportGeneratedReport(Request $request, int $id)
    {
        $this->authorizeReportAccess();

        $validated = $request->validate([
            'format' => 'required|in:pdf,docx,xlsx',
        ]);

        $report = GeneratedReport::findOrFail($id);
        $format = $validated['format'];

        $fileName = $this->generateFileName($report->report_type, $report->generated_at, $format);

        return $this->exportReportByFormat($report, $fileName, $format);
    }

    /**
     * Generate and export a business overview report on-demand
     */
    public function exportOverviewReport(Request $request)
    {
        $this->authorizeReportAccess();

        $validated = $request->validate([
            'format' => 'required|in:pdf,docx,xlsx',
        ]);

        $format = $validated['format'];
        $reportData = $this->reportService->getOverviewReport();

        $fileName = $this->generateFileName('business_overview', now(), $format);

        $report = (object) [
            'report_type' => 'business_overview',
            'generated_at' => now(),
            'data' => $reportData,
        ];

        return $this->exportReportByFormat($report, $fileName, $format);
    }

    /**
     * Generate and export a sold items report on-demand
     */
    public function exportSoldItemsReport(Request $request)
    {
        $this->authorizeReportAccess();

        $validated = $request->validate([
            'format' => 'required|in:pdf,docx,xlsx',
        ]);

        $format = $validated['format'];
        $reportData = $this->reportService->getSoldItemsReport();

        $fileName = $this->generateFileName('sold_items', now(), $format);

        $report = (object) [
            'report_type' => 'sold_items',
            'generated_at' => now(),
            'data' => $reportData,
        ];

        return $this->exportReportByFormat($report, $fileName, $format);
    }

    /**
     * Generate and export a sales report on-demand
     */
    public function exportSalesReport(Request $request)
    {
        $this->authorizeReportAccess();

        $validated = $request->validate([
            'report_type' => 'required|in:all,daily,weekly,monthly,yearly',
            'format' => 'required|in:pdf,docx,xlsx',
            'date' => 'required_if:report_type,daily,weekly|date',
            'month' => 'required_if:report_type,monthly|date_format:Y-m',
            'year' => 'required_if:report_type,yearly|integer|min:2020|max:2100',
        ]);

        $reportType = $validated['report_type'];
        $format = $validated['format'];

        // Generate report data based on type
        $reportData = match ($reportType) {
            'all' => $this->reportService->getAllSalesReport(),
            'daily' => $this->reportService->getDailySalesReport($validated['date']),
            'weekly' => $this->reportService->getWeeklySalesReport($validated['date']),
            'monthly' => $this->reportService->getMonthlySalesReport($validated['month']),
            'yearly' => $this->reportService->getYearlySalesReport((int)$validated['year']),
        };

        $typeSlug = $reportType === 'all' ? 'sales' : "sales_{$reportType}";
        $fileName = $this->generateFileName($typeSlug, now(), $format);

        $report = (object) [
            'report_type' => $typeSlug,
            'generated_at' => now(),
            'data' => $reportData,
        ];

        return $this->exportReportByFormat($report, $fileName, $format);
    }

    /**
     * Generate and export a purchases report on-demand
     */
    public function exportPurchasesReport(Request $request)
    {
        $this->authorizeReportAccess();

        $validated = $request->validate([
            'report_type' => 'required|in:all,daily,monthly',
            'format' => 'required|in:pdf,docx,xlsx',
            'date' => 'required_if:report_type,daily|date',
            'month' => 'required_if:report_type,monthly|date_format:Y-m',
        ]);

        $reportType = $validated['report_type'];
        $format = $validated['format'];

        // Generate report data based on type
        $reportData = match ($reportType) {
            'all' => $this->reportService->getAllPurchasesReport(),
            'daily' => $this->reportService->getDailyPurchasesReport($validated['date']),
            'monthly' => $this->reportService->getMonthlyPurchasesReport($validated['month']),
        };

        $typeSlug = $reportType === 'all' ? 'purchases' : "purchases_{$reportType}";
        $fileName = $this->generateFileName($typeSlug, now(), $format);

        $report = (object) [
            'report_type' => $typeSlug,
            'generated_at' => now(),
            'data' => $reportData,
        ];

        return $this->exportReportByFormat($report, $fileName, $format);
    }

    /**
     * Dispatch export by target format
     */
    private function exportReportByFormat($report, string $fileName, string $format)
    {
        return match ($format) {
            'pdf' => $this->exportAsPdf($report, $fileName),
            'docx' => $this->exportAsWord($report, $fileName),
            'xlsx' => $this->exportAsExcel($report, $fileName),
        };
    }

    /**
     * Export report as PDF
     */
    private function exportAsPdf($report, string $fileName)
    {
        $html = $this->generateReportHtml($report);
        
        $pdf = Pdf::loadHTML($html)
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'defaultFont' => 'sans-serif',
            ]);

        return $pdf->download($fileName);
    }

    /**
     * Export report as Word document
     */
    private function exportAsWord($report, string $fileName)
    {
        $tenant = $this->getTenant();
        $tenantName = $tenant?->name ?? 'Catalog Plus';

        $tempDir = $this->ensureTempExportDir();
        PhpWordSettings::setOutputEscapingEnabled(true);
        PhpWordSettings::setTempDir($tempDir);
        $phpWord = new PhpWord();
        
        // Set document properties
        $properties = $phpWord->getDocInfo();
        $properties->setCreator($tenantName);
        $properties->setTitle(ucwords(str_replace('_', ' ', $report->report_type)));
        $properties->setDescription('Generated Business Report');

        $section = $phpWord->addSection([
            'marginTop' => 1000,
            'marginBottom' => 1000,
            'marginLeft' => 1000,
            'marginRight' => 1000,
        ]);

        // Add header
        $section->addText(
            strtoupper($tenantName),
            ['bold' => true, 'size' => 16, 'color' => '1E3A8A']
        );

        $section->addText(
            ucwords(str_replace('_', ' ', $report->report_type)) . ' Report',
            ['bold' => true, 'size' => 13, 'color' => '374151']
        );

        $section->addText(
            'Generated: ' . Carbon::parse($report->generated_at)->format('d/m/y H:i'),
            ['size' => 10, 'color' => '6B7280']
        );

        if ($tenant?->phone || $tenant?->email || $tenant?->address) {
            $contacts = array_filter([$tenant->phone, $tenant->email, $tenant->address]);
            $section->addText(implode(' | ', $contacts), ['size' => 9, 'color' => '9CA3AF']);
        }

        $section->addTextBreak(1);

        // Add report content
        $this->addReportContentToWord($section, $report);

        // Save to temporary file inside Laravel storage, read bytes, and clean up immediately
        $tempFile = $this->createTempExportPath('report_docx_', 'docx');
        try {
            $writer = IOFactory::createWriter($phpWord, 'Word2007');
            $writer->save($tempFile);
            $content = file_get_contents($tempFile);
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Content-Length' => strlen($content),
        ]);
    }

    /**
     * Export report as Excel (.xlsx) workbook
     */
    private function exportAsExcel($report, string $fileName)
    {
        $tenant = $this->getTenant();
        $tenantName = $tenant?->name ?? 'Catalog Plus';
        $contacts = array_filter([
            $tenant?->phone ? "Tel: {$tenant->phone}" : null,
            $tenant?->email ? "Email: {$tenant->email}" : null,
            $tenant?->address ?: null,
        ]);
        $contactStr = implode(' | ', $contacts);

        $reportType = (string) $report->report_type;
        $data = is_array($report->data) ? $report->data : (array) $report->data;
        $title = ucwords(str_replace('_', ' ', $reportType)) . ' Report';
        $generatedAt = Carbon::parse($report->generated_at)->format('d/m/y H:i');

        $sheetName = match (true) {
            str_contains($reportType, 'overview') => 'Business Overview',
            str_contains($reportType, 'sold_items') => 'Sold Items',
            str_contains($reportType, 'sales') => 'Sales Report',
            str_contains($reportType, 'purchase') => 'Purchases Report',
            default => 'Report',
        };

        $xlsx = new SimpleXlsxBuilder($sheetName);
        $xlsx->addTitleBanner($tenantName, $title, $generatedAt, $contactStr, 7);

        if (str_contains($reportType, 'overview')) {
            $totalSales = floatval($data['total_sales'] ?? 0);
            $totalPurchases = floatval($data['total_purchases'] ?? $data['total_cost'] ?? 0);

            $xlsx->addSummaryBlock('Executive Summary', [
                ['label' => 'Total Sales Revenue (UGX)', 'value' => $totalSales, 'type' => 'currency'],
                ['label' => 'Total Purchases / Costs (UGX)', 'value' => $totalPurchases, 'type' => 'currency'],
                ['label' => 'Total Products', 'value' => (int) ($data['total_products'] ?? 0), 'type' => 'integer'],
                ['label' => 'Low Stock Items', 'value' => (int) ($data['low_stock_count'] ?? 0), 'type' => 'integer'],
                ['label' => 'Total Sales Transactions', 'value' => (int) ($data['total_transactions'] ?? 0), 'type' => 'integer'],
            ], 3);

            if (!empty($data['by_payment'])) {
                $paymentRows = array_map(fn($row) => [
                    'method' => ucwords(str_replace('_', ' ', (string) ($row['method'] ?? 'Unknown'))),
                    'total' => (float) ($row['total'] ?? 0),
                    'count' => (int) ($row['count'] ?? 0),
                ], $this->normalizeData($data['by_payment']));

                $xlsx->addTable('Sales by Payment Method', [
                    ['key' => 'method', 'label' => 'Payment Method', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'total', 'label' => 'Total Amount (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'count', 'label' => 'Transactions', 'align' => 'right', 'format' => 'integer'],
                ], $paymentRows);
            }

            if (!empty($data['top_products'])) {
                $xlsx->addTable('Top Products by Revenue', [
                    ['key' => 'rank', 'label' => '#', 'align' => 'center', 'format' => 'integer'],
                    ['key' => 'name', 'label' => 'Product Name', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'revenue', 'label' => 'Revenue (UGX)', 'align' => 'right', 'format' => 'currency'],
                ], $this->normalizeData($data['top_products']));
            }

            if (!empty($data['top_suppliers'])) {
                $xlsx->addTable('Top Suppliers by Spend', [
                    ['key' => 'rank', 'label' => '#', 'align' => 'center', 'format' => 'integer'],
                    ['key' => 'name', 'label' => 'Supplier Name', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'spend', 'label' => 'Spend (UGX)', 'align' => 'right', 'format' => 'currency'],
                ], $this->normalizeData($data['top_suppliers']));
            }
        } elseif (str_contains($reportType, 'sold_items')) {
            $summaryItems = [
                ['label' => 'Products Sold', 'value' => (int) ($data['total_products_sold'] ?? 0), 'type' => 'integer'],
                ['label' => 'Total Units Sold', 'value' => (int) ($data['total_units_sold'] ?? 0), 'type' => 'integer'],
                ['label' => 'Total Revenue (UGX)', 'value' => (float) ($data['total_revenue'] ?? 0), 'type' => 'currency'],
                [
                    'label' => 'Total Cost (UGX)',
                    'value' => ($data['total_cost'] ?? null) !== null ? (float) $data['total_cost'] : 'Unavailable',
                    'type' => ($data['total_cost'] ?? null) !== null ? 'currency' : 'text',
                ],
                [
                    'label' => 'Gross Profit (UGX)',
                    'value' => ($data['total_profit'] ?? null) !== null ? (float) $data['total_profit'] : 'Unavailable',
                    'type' => ($data['total_profit'] ?? null) !== null ? 'currency' : 'text',
                ],
                ['label' => 'Total Sales Transactions', 'value' => (int) ($data['total_transactions'] ?? 0), 'type' => 'integer'],
            ];
            $xlsx->addSummaryBlock('Executive Summary', $summaryItems, 8);

            if (!empty($data['items'])) {
                $itemRows = array_map(function ($row) {
                    $margin = $row['profit_margin'] ?? null;
                    return [
                        'name' => $row['name'] ?? '-',
                        'sku' => $row['sku'] ?? '-',
                        'category' => $row['category'] ?? 'Uncategorized',
                        'quantity_sold' => (int) ($row['quantity_sold'] ?? 0),
                        'avg_selling_price' => (float) ($row['avg_selling_price'] ?? 0),
                        'total_revenue' => (float) ($row['total_revenue'] ?? 0),
                        'total_cost' => array_key_exists('total_cost', $row) && $row['total_cost'] !== null ? (float) $row['total_cost'] : 'Unavailable',
                        'total_profit' => array_key_exists('total_profit', $row) && $row['total_profit'] !== null ? (float) $row['total_profit'] : 'Unavailable',
                        'profit_margin' => $margin !== null ? number_format((float) $margin, 1) . '%' : 'Unavailable',
                        'orders_count' => (int) ($row['orders_count'] ?? 0),
                    ];
                }, $this->normalizeData($data['items']));

                $xlsx->addTable('Sold Items Breakdown', [
                    ['key' => 'name', 'label' => 'Product Name', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'sku', 'label' => 'SKU', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'category', 'label' => 'Category', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'quantity_sold', 'label' => 'Qty Sold', 'align' => 'right', 'format' => 'integer'],
                    ['key' => 'avg_selling_price', 'label' => 'Avg Price (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'total_revenue', 'label' => 'Revenue (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'total_cost', 'label' => 'Cost (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'total_profit', 'label' => 'Profit (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'profit_margin', 'label' => 'Margin', 'align' => 'right', 'format' => 'text'],
                    ['key' => 'orders_count', 'label' => 'Orders', 'align' => 'right', 'format' => 'integer'],
                ], $itemRows);
            }
        } elseif (str_contains($reportType, 'sales')) {
            $summaryItems = [];
            if (isset($data['total_sales'])) {
                $summaryItems[] = ['label' => 'Total Sales (UGX)', 'value' => (float) $data['total_sales'], 'type' => 'currency'];
            }
            if (array_key_exists('total_cost', $data)) {
                $summaryItems[] = [
                    'label' => 'Total Cost (UGX)',
                    'value' => $data['total_cost'] !== null ? (float) $data['total_cost'] : 'Unavailable',
                    'type' => $data['total_cost'] !== null ? 'currency' : 'text',
                ];
            }
            if (array_key_exists('total_profit', $data)) {
                $summaryItems[] = [
                    'label' => 'Total Profit (UGX)',
                    'value' => $data['total_profit'] !== null ? (float) $data['total_profit'] : 'Unavailable',
                    'type' => $data['total_profit'] !== null ? 'currency' : 'text',
                ];
            }
            if (isset($data['total_transactions'])) {
                $summaryItems[] = ['label' => 'Total Transactions', 'value' => (int) $data['total_transactions'], 'type' => 'integer'];
            }
            $xlsx->addSummaryBlock('Executive Summary', $summaryItems, 7);

            if (!empty($data['by_day'])) {
                $dayRows = array_map(fn($row) => [
                    'date' => (isset($row['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $row['date']))
                        ? Carbon::createFromFormat('Y-m-d', $row['date'])->format('d/m/y')
                        : ($row['date'] ?? '-'),
                    'total' => (float) ($row['total'] ?? 0),
                    'profit' => array_key_exists('profit', $row) && $row['profit'] !== null ? (float) $row['profit'] : 'Unavailable',
                    'transactions' => (int) ($row['transactions'] ?? 0),
                ], $this->normalizeData($data['by_day']));

                $xlsx->addTable('Daily Breakdown', [
                    ['key' => 'date', 'label' => 'Date', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'total', 'label' => 'Sales (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'profit', 'label' => 'Profit (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'transactions', 'label' => 'Transactions', 'align' => 'right', 'format' => 'integer'],
                ], $dayRows);
            }

            if (!empty($data['by_month'])) {
                $monthRows = array_map(fn($row) => [
                    'month_name' => $row['month_name'] ?? '-',
                    'total' => (float) ($row['total'] ?? 0),
                    'profit' => array_key_exists('profit', $row) && $row['profit'] !== null ? (float) $row['profit'] : 'Unavailable',
                    'transactions' => (int) ($row['transactions'] ?? 0),
                ], $this->normalizeData($data['by_month']));

                $xlsx->addTable('Monthly Breakdown', [
                    ['key' => 'month_name', 'label' => 'Month', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'total', 'label' => 'Sales (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'profit', 'label' => 'Profit (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'transactions', 'label' => 'Transactions', 'align' => 'right', 'format' => 'integer'],
                ], $monthRows);
            }

            if (!empty($data['by_quarter'])) {
                $quarterRows = array_map(fn($row) => [
                    'quarter' => $row['quarter'] ?? '-',
                    'total' => (float) ($row['total'] ?? 0),
                    'profit' => array_key_exists('profit', $row) && $row['profit'] !== null ? (float) $row['profit'] : 'Unavailable',
                    'transactions' => (int) ($row['transactions'] ?? 0),
                ], $this->normalizeData($data['by_quarter']));

                $xlsx->addTable('Quarterly Breakdown', [
                    ['key' => 'quarter', 'label' => 'Quarter', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'total', 'label' => 'Sales (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'profit', 'label' => 'Profit (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'transactions', 'label' => 'Transactions', 'align' => 'right', 'format' => 'integer'],
                ], $quarterRows);
            }

            if (!empty($data['by_payment'])) {
                $paymentRows = array_map(fn($row) => [
                    'method' => ucwords(str_replace('_', ' ', (string) ($row['method'] ?? 'cash'))),
                    'total' => (float) ($row['total'] ?? 0),
                    'count' => (int) ($row['count'] ?? 0),
                ], $this->normalizeData($data['by_payment']));

                $xlsx->addTable('Payment Methods', [
                    ['key' => 'method', 'label' => 'Payment Method', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'total', 'label' => 'Amount (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'count', 'label' => 'Transactions', 'align' => 'right', 'format' => 'integer'],
                ], $paymentRows);
            }

            if (!empty($data['sales'])) {
                $salesRows = $this->buildSalesDetailRows($data['sales'], true);
                $xlsx->addTable('Sales Transactions Detail', [
                    ['key' => 'date', 'label' => 'Date/Time', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'customer', 'label' => 'Customer', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'cashier', 'label' => 'Cashier', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'payment', 'label' => 'Payment', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'items', 'label' => 'Items', 'align' => 'right', 'format' => 'integer'],
                    ['key' => 'amount', 'label' => 'Total (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'profit', 'label' => 'Profit (UGX)', 'align' => 'right', 'format' => 'currency'],
                ], $salesRows);
            }
        } elseif (str_contains($reportType, 'purchase')) {
            $totalAmt = (float) ($data['total_amount'] ?? $data['total_purchases'] ?? 0);
            $summaryItems = [
                ['label' => 'Total Purchases (UGX)', 'value' => $totalAmt, 'type' => 'currency'],
            ];
            if (isset($data['total_transactions'])) {
                $summaryItems[] = ['label' => 'Total Transactions', 'value' => (int) $data['total_transactions'], 'type' => 'integer'];
            }
            if (isset($data['total_items'])) {
                $summaryItems[] = ['label' => 'Total Items', 'value' => (int) $data['total_items'], 'type' => 'integer'];
            }
            $xlsx->addSummaryBlock('Executive Summary', $summaryItems, 5);

            if (!empty($data['by_supplier'])) {
                $xlsx->addTable('Purchases by Supplier', [
                    ['key' => 'supplier', 'label' => 'Supplier', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'total_amount', 'label' => 'Amount (UGX)', 'align' => 'right', 'format' => 'currency'],
                    ['key' => 'transactions', 'label' => 'Transactions', 'align' => 'right', 'format' => 'integer'],
                ], $this->normalizeData($data['by_supplier']));
            }

            if (!empty($data['purchases'])) {
                $purchaseRows = $this->buildPurchasesDetailRows($data['purchases'], true);
                $xlsx->addTable('Purchase Orders Detail', [
                    ['key' => 'id', 'label' => 'Order #', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'date', 'label' => 'Date', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'supplier', 'label' => 'Supplier', 'align' => 'left', 'format' => 'text'],
                    ['key' => 'items', 'label' => 'Items', 'align' => 'right', 'format' => 'integer'],
                    ['key' => 'total', 'label' => 'Total Spent (UGX)', 'align' => 'right', 'format' => 'currency'],
                ], $purchaseRows);
            }
        }

        $tempFile = $this->createTempExportPath('report_xlsx_', 'xlsx');
        try {
            $xlsx->save($tempFile);
            $content = file_get_contents($tempFile);
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }

        return response($content, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Content-Length' => strlen($content),
        ]);
    }

    /**
     * Ensure a writable, app-scoped temporary export directory exists
     */
    private function ensureTempExportDir(): string
    {
        $dir = storage_path('app/private/report-exports');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Build a unique temporary file path for generated exports
     */
    private function createTempExportPath(string $prefix, string $extension): string
    {
        $dir = $this->ensureTempExportDir();
        return $dir . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8)) . '.' . $extension;
    }

    /**
     * Normalize sales models/arrays into transaction rows for PDF, Word, and Excel
     */
    private function buildSalesDetailRows($sales, bool $rawNumeric = false): array
    {
        $salesRows = [];
        foreach ($sales as $sale) {
            $saleArr = is_array($sale) ? $sale : (method_exists($sale, 'toArray') ? $sale->toArray() : (array) $sale);
            $customer = $saleArr['customer']['name'] ?? 'Walk-in';
            $cashier = $saleArr['user']['name'] ?? 'Staff';
            $itemsCount = count($saleArr['sale_items'] ?? $saleArr['saleItems'] ?? []);
            $saleDate = Carbon::parse($saleArr['sale_date'] ?? $saleArr['created_at'] ?? now())->format('d/m/y H:i');
            $amountVal = (float) ($saleArr['total_amount'] ?? 0);
            $hasProfit = array_key_exists('profit', $saleArr) && $saleArr['profit'] !== null;
            $profitVal = $hasProfit ? (float) $saleArr['profit'] : null;

            $salesRows[] = [
                'date' => $saleDate,
                'customer' => $customer,
                'cashier' => $cashier,
                'payment' => ucwords(str_replace('_', ' ', (string) ($saleArr['payment_method'] ?? 'cash'))),
                'items' => $itemsCount,
                'amount' => $rawNumeric ? $amountVal : number_format($amountVal, 2),
                'profit' => $profitVal === null
                    ? 'Unavailable'
                    : ($rawNumeric ? $profitVal : number_format($profitVal, 2)),
            ];
        }
        return $salesRows;
    }

    /**
     * Normalize purchase models/arrays into order detail rows for PDF, Word, and Excel
     */
    private function buildPurchasesDetailRows($purchases, bool $rawNumeric = false): array
    {
        $purchaseRows = [];
        foreach ($purchases as $p) {
            $pArr = is_array($p) ? $p : (method_exists($p, 'toArray') ? $p->toArray() : (array) $p);
            $supplier = $pArr['supplier']['name'] ?? 'Unknown';
            $pDate = Carbon::parse($pArr['purchase_date'] ?? $pArr['created_at'] ?? now())->format('d/m/y');
            $itemsCount = count($pArr['purchase_items'] ?? $pArr['purchaseItems'] ?? []);
            $totalVal = (float) ($pArr['total_amount'] ?? 0);

            $purchaseRows[] = [
                'id' => '#' . ($pArr['id'] ?? '-'),
                'date' => $pDate,
                'supplier' => $supplier,
                'items' => $itemsCount,
                'total' => $rawNumeric ? $totalVal : number_format($totalVal, 2),
            ];
        }
        return $purchaseRows;
    }

    private function getTenant()
    {
        return Auth::user()?->tenant ?? (app()->bound('current_tenant') ? app('current_tenant') : null);
    }

    /**
     * Generate HTML for PDF report
     */
    private function generateReportHtml($report): string
    {
        $reportType = $report->report_type;
        $data = is_array($report->data) ? $report->data : (array) $report->data;
        $generatedAt = Carbon::parse($report->generated_at)->format('d/m/y H:i');

        $tenant = $this->getTenant();
        $tenantName = $tenant?->name ?? 'Catalog Plus';
        $tenantContacts = [];
        if ($tenant?->phone) $tenantContacts[] = "Tel: {$tenant->phone}";
        if ($tenant?->email) $tenantContacts[] = "Email: {$tenant->email}";
        if ($tenant?->address) $tenantContacts[] = $tenant->address;
        $contactStr = implode(' | ', $tenantContacts);

        $title = ucwords(str_replace('_', ' ', $reportType));

        $html = "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='utf-8'>
            <title>{$title} - {$tenantName}</title>
            <style>
                body {
                    font-family: Helvetica, Arial, sans-serif;
                    font-size: 10pt;
                    color: #1F2937;
                    margin: 20px;
                }
                .header {
                    text-align: center;
                    margin-bottom: 24px;
                    border-bottom: 2px solid #2563EB;
                    padding-bottom: 14px;
                }
                .header .tenant-name {
                    font-size: 20pt;
                    font-weight: bold;
                    color: #1E3A8A;
                    margin: 0 0 4px 0;
                    text-transform: uppercase;
                    letter-spacing: 0.5px;
                }
                .header h1 {
                    color: #374151;
                    font-size: 15pt;
                    margin: 0 0 4px 0;
                }
                .header .date {
                    color: #6B7280;
                    font-size: 9pt;
                }
                .header .contacts {
                    color: #9CA3AF;
                    font-size: 8.5pt;
                    margin-top: 4px;
                }
                .summary {
                    background: #F8FAFC;
                    border: 1px solid #E2E8F0;
                    padding: 14px 16px;
                    margin: 18px 0;
                }
                .summary-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin: 0;
                    table-layout: fixed;
                }
                .summary-table td {
                    border: none;
                    background: transparent !important;
                    padding: 4px 10px 4px 0;
                    vertical-align: top;
                }
                .summary-table td:last-child {
                    padding-right: 0;
                }
                .summary-grid {
                    width: 100%;
                }
                .summary-item {
                    display: inline-block;
                    width: 48%;
                    margin-bottom: 12px;
                    vertical-align: top;
                }
                .summary-label {
                    font-weight: bold;
                    color: #64748B;
                    font-size: 8pt;
                    text-transform: uppercase;
                    letter-spacing: 0.05em;
                }
                .summary-value {
                    font-size: 12.5pt;
                    color: #0F172A;
                    font-weight: bold;
                    margin-top: 4px;
                }
                .summary-value.profit {
                    color: #16A34A;
                }
                .summary-value.cost {
                    color: #DC2626;
                }
                table.report-table {
                    width: 100%;
                    border-collapse: collapse;
                    margin: 14px 0 22px 0;
                    border: 1px solid #E2E8F0;
                    table-layout: fixed;
                }
                table.report-table th {
                    background: #2563EB;
                    color: #ffffff;
                    padding: 9px 12px;
                    text-align: left;
                    font-size: 8.5pt;
                    font-weight: bold;
                    text-transform: uppercase;
                    letter-spacing: 0.04em;
                    vertical-align: middle;
                }
                table.report-table td {
                    border-bottom: 1px solid #E2E8F0;
                    padding: 8px 12px;
                    font-size: 8.5pt;
                    color: #334155;
                    vertical-align: middle;
                    word-wrap: break-word;
                }
                table.report-table tr:nth-child(even) td {
                    background: #F8FAFC;
                }
                table.report-table th.text-right,
                table.report-table td.text-right,
                .text-right {
                    text-align: right;
                }
                table.report-table th.text-center,
                table.report-table td.text-center,
                .text-center {
                    text-align: center;
                }
                .nowrap {
                    white-space: nowrap;
                }
                .section-title {
                    color: #0F172A;
                    font-size: 12pt;
                    font-weight: bold;
                    margin: 22px 0 8px 0;
                    border-bottom: 1.5px solid #CBD5E1;
                    padding-bottom: 4px;
                }
                .footer {
                    margin-top: 30px;
                    text-align: center;
                    color: #94A3B8;
                    font-size: 8pt;
                    border-top: 1px solid #E2E8F0;
                    padding-top: 8px;
                }
            </style>
        </head>
        <body>
            <div class='header'>
                <div class='tenant-name'>{$tenantName}</div>
                <h1>{$title} Report</h1>
                <div class='date'>Generated: {$generatedAt}</div>
                " . ($contactStr ? "<div class='contacts'>{$contactStr}</div>" : "") . "
            </div>
        ";

        // Add report-specific content
        if (str_contains($reportType, 'overview')) {
            $html .= $this->generateOverviewReportHtml($data);
        } elseif (str_contains($reportType, 'sold_items')) {
            $html .= $this->generateSoldItemsReportHtml($data);
        } elseif (str_contains($reportType, 'sales')) {
            $html .= $this->generateSalesReportHtml($data, $reportType);
        } elseif (str_contains($reportType, 'purchase')) {
            $html .= $this->generatePurchasesReportHtml($data, $reportType);
        }

        $html .= "
            <div class='footer'>
                <p>{$tenantName}</p>
            </div>
        </body>
        </html>
        ";

        return $html;
    }

    /**
     * Generate HTML for Overview report
     */
    private function generateOverviewReportHtml(array $data): string
    {
        $totalSales = floatval($data['total_sales'] ?? 0);
        $totalPurchases = floatval($data['total_purchases'] ?? $data['total_cost'] ?? 0);

        $html = "<div class='summary'>";
        $html .= "<table class='summary-table'><tr>";
        $html .= "<td style='width: 34%;'>
            <div class='summary-label'>Total Sales Revenue</div>
            <div class='summary-value'>UGX " . number_format($totalSales, 2) . "</div>
        </td>";

        $html .= "<td style='width: 34%;'>
            <div class='summary-label'>Total Purchases / Costs</div>
            <div class='summary-value cost'>UGX " . number_format($totalPurchases, 2) . "</div>
        </td>";

        $html .= "<td style='width: 32%;'>
            <div class='summary-label'>Inventory Status</div>
            <div class='summary-value'>" . number_format($data['total_products'] ?? 0) . " products (" . ($data['low_stock_count'] ?? 0) . " low stock)</div>
        </td>";
        $html .= "</tr></table>";
        $html .= "</div>";

        if (!empty($data['by_payment'])) {
            $html .= $this->generateTableHtml('Sales by Payment Method', $data['by_payment'], [
                'method' => 'Payment Method',
                'total' => 'Total Amount (UGX)',
                'count' => 'Transactions'
            ], [
                'method' => '46%',
                'total' => '34%',
                'count' => '20%',
            ]);
        }

        if (!empty($data['top_products'])) {
            $html .= $this->generateTableHtml('Top Products by Revenue', $data['top_products'], [
                'rank' => '#',
                'name' => 'Product Name',
                'revenue' => 'Revenue (UGX)'
            ], [
                'rank' => '8%',
                'name' => '62%',
                'revenue' => '30%',
            ]);
        }

        if (!empty($data['top_suppliers'])) {
            $html .= $this->generateTableHtml('Top Suppliers by Spend', $data['top_suppliers'], [
                'rank' => '#',
                'name' => 'Supplier Name',
                'spend' => 'Spend (UGX)'
            ], [
                'rank' => '8%',
                'name' => '62%',
                'spend' => '30%',
            ]);
        }

        return $html;
    }

    /**
     * Generate HTML for Sold Items report
     */
    private function generateSoldItemsReportHtml(array $data): string
    {
        $totalProducts = (int) ($data['total_products_sold'] ?? 0);
        $totalUnits = (int) ($data['total_units_sold'] ?? 0);
        $totalRevenue = (float) ($data['total_revenue'] ?? 0);
        $hasProfit = array_key_exists('total_profit', $data) && $data['total_profit'] !== null;
        $totalProfit = $hasProfit ? (float) $data['total_profit'] : null;

        $profitHtml = $totalProfit === null
            ? "<div class='summary-value cost'>Unavailable</div>"
            : "<div class='summary-value " . ($totalProfit >= 0 ? 'profit' : 'cost') . "'>UGX " . number_format($totalProfit, 2) . "</div>";

        $html = "<div class='summary'>";
        $html .= "<table class='summary-table'><tr>";
        $html .= "<td style='width: 22%;'>
            <div class='summary-label'>Products Sold</div>
            <div class='summary-value'>" . number_format($totalProducts) . "</div>
        </td>";
        $html .= "<td style='width: 22%;'>
            <div class='summary-label'>Units Sold</div>
            <div class='summary-value'>" . number_format($totalUnits) . "</div>
        </td>";
        $html .= "<td style='width: 28%;'>
            <div class='summary-label'>Total Revenue</div>
            <div class='summary-value'>UGX " . number_format($totalRevenue, 2) . "</div>
        </td>";
        $html .= "<td style='width: 28%;'>
            <div class='summary-label'>Gross Profit</div>
            {$profitHtml}
        </td>";
        $html .= "</tr></table>";
        $html .= "</div>";

        if (!empty($data['items'])) {
            $html .= $this->generateTableHtml('Sold Items Breakdown', $data['items'], [
                'name' => 'Product',
                'sku' => 'SKU',
                'category' => 'Category',
                'quantity_sold' => 'Qty Sold',
                'avg_selling_price' => 'Avg Price',
                'total_revenue' => 'Revenue (UGX)',
                'total_profit' => 'Profit (UGX)',
            ], [
                'name' => '23%',
                'sku' => '11%',
                'category' => '13%',
                'quantity_sold' => '10%',
                'avg_selling_price' => '14%',
                'total_revenue' => '15%',
                'total_profit' => '14%',
            ]);
        }

        return $html;
    }

    /**
     * Generate HTML for sales report data
     */
    private function generateSalesReportHtml(array $data, string $reportType): string
    {
        $html = "<div class='summary'>";

        // Summary metrics
        if (isset($data['total_sales'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Sales</div>
                <div class='summary-value'>UGX " . number_format((float)$data['total_sales'], 2) . "</div>
            </div>";
        }

        if (isset($data['total_profit'])) {
            $profit = (float)$data['total_profit'];
            $class = $profit >= 0 ? 'profit' : 'cost';
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Profit</div>
                <div class='summary-value {$class}'>UGX " . number_format($profit, 2) . "</div>
            </div>";
        }

        if (isset($data['total_cost'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Cost</div>
                <div class='summary-value'>UGX " . number_format((float)$data['total_cost'], 2) . "</div>
            </div>";
        }

        if (isset($data['total_transactions'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Transactions</div>
                <div class='summary-value'>" . number_format((int)$data['total_transactions']) . "</div>
            </div>";
        }

        $html .= "</div>";

        // Add breakdown tables based on report type
        if (!empty($data['by_day'])) {
            $html .= $this->generateTableHtml('Daily Breakdown', $data['by_day'], [
                'date' => 'Date',
                'total' => 'Sales (UGX)',
                'profit' => 'Profit (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['by_month'])) {
            $html .= $this->generateTableHtml('Monthly Breakdown', $data['by_month'], [
                'month_name' => 'Month',
                'total' => 'Sales (UGX)',
                'profit' => 'Profit (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['by_quarter'])) {
            $html .= $this->generateTableHtml('Quarterly Breakdown', $data['by_quarter'], [
                'quarter' => 'Quarter',
                'total' => 'Sales (UGX)',
                'profit' => 'Profit (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['by_payment'])) {
            $html .= $this->generateTableHtml('Payment Methods', $data['by_payment'], [
                'method' => 'Method',
                'total' => 'Amount (UGX)',
                'count' => 'Transactions'
            ]);
        }

        // Add sales transactions detail table if present
        if (!empty($data['sales'])) {
            $salesRows = $this->buildSalesDetailRows($data['sales'], false);

            $html .= $this->generateTableHtml('Sales Transactions Detail', $salesRows, [
                'date' => 'Date/Time',
                'customer' => 'Customer',
                'cashier' => 'Cashier',
                'payment' => 'Payment',
                'items' => 'Items',
                'amount' => 'Total (UGX)',
                'profit' => 'Profit (UGX)',
            ], [
                'date' => '15%',
                'customer' => '16%',
                'cashier' => '13%',
                'payment' => '14%',
                'items' => '8%',
                'amount' => '17%',
                'profit' => '17%',
            ]);
        }

        return $html;
    }

    /**
     * Generate HTML for purchases report data
     */
    private function generatePurchasesReportHtml(array $data, string $reportType): string
    {
        $html = "<div class='summary'>";

        if (isset($data['total_amount'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Purchases</div>
                <div class='summary-value cost'>UGX " . number_format((float)$data['total_amount'], 2) . "</div>
            </div>";
        }

        if (isset($data['total_purchases'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Purchases</div>
                <div class='summary-value cost'>UGX " . number_format((float)$data['total_purchases'], 2) . "</div>
            </div>";
        }

        if (isset($data['total_transactions'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Transactions</div>
                <div class='summary-value'>" . number_format((int)$data['total_transactions']) . "</div>
            </div>";
        }

        if (isset($data['total_items'])) {
            $html .= "<div class='summary-item'>
                <div class='summary-label'>Total Items</div>
                <div class='summary-value'>" . number_format((int)$data['total_items']) . "</div>
            </div>";
        }

        $html .= "</div>";

        if (!empty($data['by_supplier'])) {
            $html .= $this->generateTableHtml('Purchases by Supplier', $data['by_supplier'], [
                'supplier' => 'Supplier',
                'total_amount' => 'Amount (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        // Add purchases details table if present
        if (!empty($data['purchases'])) {
            $purchaseRows = $this->buildPurchasesDetailRows($data['purchases'], false);

            $html .= $this->generateTableHtml('Purchase Orders Detail', $purchaseRows, [
                'id' => 'Order #',
                'date' => 'Date',
                'supplier' => 'Supplier',
                'items' => 'Items',
                'total' => 'Total Spent (UGX)',
            ], [
                'id' => '12%',
                'date' => '14%',
                'supplier' => '38%',
                'items' => '12%',
                'total' => '24%',
            ]);
        }

        return $html;
    }

    /**
     * Safely normalize data to array of arrays
     */
    private function normalizeData($data): array
    {
        if ($data instanceof \Illuminate\Support\Collection) {
            $data = $data->all();
        } elseif (!is_array($data)) {
            $data = (array) $data;
        }

        return array_map(function ($row) {
            if ($row instanceof \Illuminate\Database\Eloquent\Model) {
                return $row->toArray();
            }
            if (is_object($row)) {
                return (array) $row;
            }
            return $row;
        }, $data);
    }

    /**
     * Determine horizontal alignment class for a report table column
     */
    private function getColumnAlignClass(string $key): string
    {
        if ($key === 'rank') {
            return 'text-center';
        }

        if (
            str_contains($key, 'total') ||
            str_contains($key, 'profit') ||
            str_contains($key, 'cost') ||
            str_contains($key, 'amount') ||
            str_contains($key, 'revenue') ||
            str_contains($key, 'spend') ||
            str_contains($key, 'price') ||
            str_contains($key, 'margin') ||
            str_contains($key, 'quantity') ||
            str_contains($key, 'count') ||
            str_contains($key, 'transactions') ||
            str_contains($key, 'items')
        ) {
            return 'text-right';
        }

        return '';
    }

    /**
     * Generate an HTML table
     */
    private function generateTableHtml(string $title, $data, array $columns, array $columnWidths = []): string
    {
        $normalizedData = $this->normalizeData($data);

        if (empty($normalizedData)) {
            return '';
        }

        $html = "<h2 class='section-title'>{$title}</h2>";
        $html .= "<table class='report-table'>";
        $html .= "<thead><tr>";

        foreach ($columns as $key => $header) {
            $align = $this->getColumnAlignClass($key);
            $classAttr = $align !== '' ? " class='{$align}'" : "";
            $widthAttr = isset($columnWidths[$key]) ? " style='width: {$columnWidths[$key]};'" : "";
            $html .= "<th{$classAttr}{$widthAttr}>{$header}</th>";
        }

        $html .= "</tr></thead><tbody>";

        foreach ($normalizedData as $row) {
            $rowArr = (array) $row;
            $html .= "<tr>";
            foreach (array_keys($columns) as $key) {
                $hasKey = array_key_exists($key, $rowArr);
                $rawValue = $hasKey ? $rowArr[$key] : null;
                $isCurrency = str_contains($key, 'total') || str_contains($key, 'profit') || str_contains($key, 'cost') || str_contains($key, 'amount') || str_contains($key, 'revenue') || str_contains($key, 'spend') || str_contains($key, 'price');
                $isInteger = str_contains($key, 'count') || str_contains($key, 'transactions') || str_contains($key, 'items') || str_contains($key, 'quantity');
                $isMargin = str_contains($key, 'margin');

                if ($rawValue === null && ($isMargin || str_contains($key, 'profit') || str_contains($key, 'cost'))) {
                    $value = 'Unavailable';
                } else {
                    $value = $rawValue ?? '-';
                }

                // Standardize ISO date strings in date columns to DD/MM/YY
                if ($key === 'date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $value = Carbon::createFromFormat('Y-m-d', $value)->format('d/m/y');
                }

                // Humanize payment method names (e.g. mobile_money -> Mobile Money)
                if ($key === 'method' && is_string($value) && $value !== '-') {
                    $value = ucwords(str_replace('_', ' ', $value));
                }

                // Format numeric values
                if (is_numeric($value) && $isMargin) {
                    $value = number_format((float)$value, 1) . '%';
                } elseif (is_numeric($value) && $isCurrency) {
                    $value = number_format((float)$value, 2);
                } elseif (is_numeric($value) && $isInteger) {
                    $value = number_format((int)$value);
                }

                $classes = [];
                $align = $this->getColumnAlignClass($key);
                if ($align !== '') {
                    $classes[] = $align;
                }
                if ($isCurrency || $isInteger || $isMargin || $key === 'date' || $key === 'rank') {
                    $classes[] = 'nowrap';
                }

                $classAttr = !empty($classes) ? " class='" . implode(' ', $classes) . "'" : "";
                $escapedVal = htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
                $html .= "<td{$classAttr}>{$escapedVal}</td>";
            }
            $html .= "</tr>";
        }

        $html .= "</tbody></table>";

        return $html;
    }

    /**
     * Add report content to Word document
     */
    private function addReportContentToWord($section, $report)
    {
        $data = is_array($report->data) ? $report->data : (array) $report->data;
        $reportType = $report->report_type;

        // Summary section
        $section->addText('Executive Summary', ['bold' => true, 'size' => 14, 'color' => '1E3A8A']);
        $section->addTextBreak(1);

        // Add summary metrics
        if (str_contains($reportType, 'overview')) {
            $totalSales = floatval($data['total_sales'] ?? 0);
            $totalPurchases = floatval($data['total_purchases'] ?? $data['total_cost'] ?? 0);

            $section->addText('Total Sales: UGX ' . number_format($totalSales, 2), ['bold' => true, 'size' => 11]);
            $section->addText('Total Purchases / Costs: UGX ' . number_format($totalPurchases, 2), ['size' => 11]);
            $section->addText('Total Products: ' . ($data['total_products'] ?? 0) . ' (' . ($data['low_stock_count'] ?? 0) . ' low stock)', ['size' => 11]);
        } elseif (str_contains($reportType, 'sold_items')) {
            $section->addText('Products Sold: ' . number_format((int) ($data['total_products_sold'] ?? 0)), ['bold' => true, 'size' => 11]);
            $section->addText('Total Units Sold: ' . number_format((int) ($data['total_units_sold'] ?? 0)), ['size' => 11]);
            $section->addText('Total Revenue: UGX ' . number_format((float) ($data['total_revenue'] ?? 0), 2), ['bold' => true, 'size' => 11]);
            if (array_key_exists('total_cost', $data)) {
                $costText = $data['total_cost'] !== null ? 'UGX ' . number_format((float) $data['total_cost'], 2) : 'Unavailable';
                $section->addText('Total Cost: ' . $costText, ['size' => 11]);
            }
            if (array_key_exists('total_profit', $data)) {
                $profitVal = $data['total_profit'];
                if ($profitVal !== null) {
                    $section->addText('Gross Profit: UGX ' . number_format((float) $profitVal, 2), ['bold' => true, 'color' => ((float) $profitVal >= 0 ? '16A34A' : 'DC2626'), 'size' => 11]);
                } else {
                    $section->addText('Gross Profit: Unavailable', ['bold' => true, 'color' => 'DC2626', 'size' => 11]);
                }
            }
        } elseif (str_contains($reportType, 'sales')) {
            if (isset($data['total_sales'])) {
                $section->addText('Total Sales: UGX ' . number_format((float)$data['total_sales'], 2), ['bold' => true, 'size' => 11]);
            }
            if (isset($data['total_profit'])) {
                $profit = (float)$data['total_profit'];
                $section->addText('Total Profit: UGX ' . number_format($profit, 2), ['bold' => true, 'color' => ($profit >= 0 ? '16A34A' : 'DC2626'), 'size' => 11]);
            }
            if (isset($data['total_cost'])) {
                $section->addText('Total Cost: UGX ' . number_format((float)$data['total_cost'], 2), ['size' => 11]);
            }
        } elseif (str_contains($reportType, 'purchase')) {
            $totalAmt = (float)($data['total_amount'] ?? $data['total_purchases'] ?? 0);
            $section->addText('Total Purchases: UGX ' . number_format($totalAmt, 2), ['bold' => true, 'color' => 'DC2626', 'size' => 11]);
            if (isset($data['total_items'])) {
                $section->addText('Total Items: ' . number_format((int)$data['total_items']), ['size' => 11]);
            }
        }

        if (isset($data['total_transactions'])) {
            $section->addText('Total Transactions: ' . number_format((int)$data['total_transactions']), ['size' => 11]);
        }

        $section->addTextBreak(1);

        // Add tables for breakdown data
        if (!empty($data['by_day'])) {
            $this->addTableToWord($section, 'Daily Breakdown', $data['by_day'], [
                'date' => 'Date',
                'total' => 'Sales (UGX)',
                'profit' => 'Profit (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['by_month'])) {
            $this->addTableToWord($section, 'Monthly Breakdown', $data['by_month'], [
                'month_name' => 'Month',
                'total' => 'Sales (UGX)',
                'profit' => 'Profit (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['by_quarter'])) {
            $this->addTableToWord($section, 'Quarterly Breakdown', $data['by_quarter'], [
                'quarter' => 'Quarter',
                'total' => 'Sales (UGX)',
                'profit' => 'Profit (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['by_payment'])) {
            $this->addTableToWord($section, 'Payment Methods', $data['by_payment'], [
                'method' => 'Method',
                'total' => 'Amount (UGX)',
                'count' => 'Count'
            ]);
        }

        if (!empty($data['by_supplier'])) {
            $this->addTableToWord($section, 'Purchases by Supplier', $data['by_supplier'], [
                'supplier' => 'Supplier',
                'total_amount' => 'Amount (UGX)',
                'transactions' => 'Transactions'
            ]);
        }

        if (!empty($data['top_products'])) {
            $this->addTableToWord($section, 'Top Products by Revenue', $data['top_products'], [
                'rank' => '#',
                'name' => 'Product Name',
                'revenue' => 'Revenue (UGX)'
            ]);
        }

        if (!empty($data['top_suppliers'])) {
            $this->addTableToWord($section, 'Top Suppliers by Spend', $data['top_suppliers'], [
                'rank' => '#',
                'name' => 'Supplier Name',
                'spend' => 'Spend (UGX)'
            ]);
        }

        if (!empty($data['items'])) {
            $this->addTableToWord($section, 'Sold Items Breakdown', $data['items'], [
                'name' => 'Product',
                'sku' => 'SKU',
                'category' => 'Category',
                'quantity_sold' => 'Qty Sold',
                'avg_selling_price' => 'Avg Price (UGX)',
                'total_revenue' => 'Revenue (UGX)',
                'total_profit' => 'Profit (UGX)',
            ]);
        }

        if (!empty($data['sales'])) {
            $salesRows = $this->buildSalesDetailRows($data['sales'], false);
            $this->addTableToWord($section, 'Sales Transactions Detail', $salesRows, [
                'date' => 'Date/Time',
                'customer' => 'Customer',
                'cashier' => 'Cashier',
                'payment' => 'Payment',
                'items' => 'Items',
                'amount' => 'Total (UGX)',
                'profit' => 'Profit (UGX)',
            ]);
        }

        if (!empty($data['purchases'])) {
            $purchaseRows = $this->buildPurchasesDetailRows($data['purchases'], false);
            $this->addTableToWord($section, 'Purchase Orders Detail', $purchaseRows, [
                'id' => 'Order #',
                'date' => 'Date',
                'supplier' => 'Supplier',
                'items' => 'Items',
                'total' => 'Total Spent (UGX)',
            ]);
        }
    }

    /**
     * Add a table to Word document
     */
    private function addTableToWord($section, string $title, $data, array $columns)
    {
        $normalizedData = $this->normalizeData($data);

        if (empty($normalizedData)) {
            return;
        }

        $section->addText($title, ['bold' => true, 'size' => 12, 'color' => '1E3A8A']);
        $section->addTextBreak(1);

        $table = $section->addTable([
            'borderSize' => 6,
            'borderColor' => 'E5E7EB',
            'width' => 100 * 50,
            'unit' => 'pct'
        ]);

        // Header row
        $table->addRow();
        foreach ($columns as $header) {
            $table->addCell(2000, ['bgColor' => '2563EB'])
                ->addText($header, ['bold' => true, 'color' => 'FFFFFF', 'size' => 10]);
        }

        // Data rows
        foreach ($normalizedData as $row) {
            $rowArr = (array) $row;
            $table->addRow();
            foreach (array_keys($columns) as $key) {
                $rawValue = array_key_exists($key, $rowArr) ? $rowArr[$key] : null;
                $isCurrency = str_contains($key, 'total') || str_contains($key, 'profit') || str_contains($key, 'cost') || str_contains($key, 'amount') || str_contains($key, 'revenue') || str_contains($key, 'spend') || str_contains($key, 'price');
                $isInteger = str_contains($key, 'count') || str_contains($key, 'transactions') || str_contains($key, 'items') || str_contains($key, 'quantity');

                if ($rawValue === null && (str_contains($key, 'profit') || str_contains($key, 'cost'))) {
                    $value = 'Unavailable';
                } else {
                    $value = $rawValue ?? '-';
                }

                // Standardize ISO date strings in date columns to DD/MM/YY
                if ($key === 'date' && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                    $value = Carbon::createFromFormat('Y-m-d', $value)->format('d/m/y');
                }

                // Humanize payment method names
                if ($key === 'method' && is_string($value) && $value !== '-') {
                    $value = ucwords(str_replace('_', ' ', $value));
                }

                // Format numeric values
                if (is_numeric($value) && $isCurrency) {
                    $value = number_format((float)$value, 2);
                } elseif (is_numeric($value) && $isInteger) {
                    $value = number_format((int)$value);
                }

                $table->addCell(2000)->addText((string)$value, ['size' => 9]);
            }
        }

        $section->addTextBreak(1);
    }

    /**
     * Generate a standardized filename
     */
    private function generateFileName(string $reportType, $date, string $format): string
    {
        $timestamp = Carbon::parse($date)->format('Y-m-d_His');
        $cleanType = str_replace('_', '-', $reportType);
        return "{$cleanType}-report-{$timestamp}.{$format}";
    }

    /**
     * List all available generated reports for export
     */
    public function listGeneratedReports(): JsonResponse
    {
        $this->authorizeReportAccess();

        $reports = GeneratedReport::orderBy('generated_at', 'desc')
            ->select('id', 'report_type', 'generated_at')
            ->get()
            ->map(fn($report) => [
                'id' => $report->id,
                'report_type' => $report->report_type,
                'generated_at' => $report->generated_at->format('Y-m-d H:i:s'),
                'export_urls' => [
                    'pdf' => route('reports.export-generated', ['id' => $report->id, 'format' => 'pdf']),
                    'docx' => route('reports.export-generated', ['id' => $report->id, 'format' => 'docx']),
                    'xlsx' => route('reports.export-generated', ['id' => $report->id, 'format' => 'xlsx']),
                ]
            ]);

        return response()->json([
            'success' => true,
            'data' => $reports
        ]);
    }
}
