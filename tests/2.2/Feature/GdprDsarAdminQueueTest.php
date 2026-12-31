<?php
declare(strict_types=1);

namespace Tests\PluginLocal\GdprDsar\V22\Feature;

use Tests\Support\Database\TestDb;
use Tests\Support\Traits\PluginLocalTestConcerns;
use Tests\Support\zcFeatureTestCaseAdmin;

class GdprDsarAdminQueueTest extends zcFeatureTestCaseAdmin
{
    use PluginLocalTestConcerns;

    public function testAdminQueueShowsAndApprovesSubmittedRequest(): void
    {
        $this->prepareInstalledPlugin();
        $requestId = $this->seedSubmittedExportRequest();
        $this->browserAdminLogin();

        $queue = $this->visit('/admin/index.php?cmd=gdpr_dsar_admin');
        $this->assertStringContainsString('GDPR / DSAR Request Queue', $queue);
        $this->assertStringContainsString('queue-test@example.com', $queue);
        $this->assertStringContainsString('Please approve my export.', $queue);
        $this->assertStringContainsString('submitted', $queue);

        $approved = $this->visit('/admin/index.php?cmd=gdpr_dsar_admin&action=approve&request_id=' . $requestId);
        $this->assertStringContainsString('approved', $approved);

        $this->assertSame('approved', $this->requestStatus($requestId));
        $this->assertSame(1, $this->countAuditEvents($requestId, 'approve_request'));
    }

    public function testAdminQueueShowsSlaDueSoonAndOverdueRequests(): void
    {
        $this->prepareInstalledPlugin();
        $this->seedSubmittedExportRequest('on-track@example.com', 'On track request.', '-5 days');
        $this->seedSubmittedExportRequest('due-soon@example.com', 'Due soon request.', '-30 days +1 hour');
        $this->seedSubmittedExportRequest('overdue@example.com', 'Overdue request.', '-31 days');
        $this->browserAdminLogin();

        $queue = $this->visit('/admin/index.php?cmd=gdpr_dsar_admin');
        $this->assertStringContainsString('SLA Monitoring', $queue);
        $this->assertStringContainsString('Open Requests:</strong> 3', $queue);
        $this->assertStringContainsString('Due Soon:</strong> 1', $queue);
        $this->assertStringContainsString('Overdue:</strong> 1', $queue);
        $this->assertStringContainsString('on-track@example.com', $queue);
        $this->assertStringContainsString('due-soon@example.com', $queue);
        $this->assertStringContainsString('overdue@example.com', $queue);
        $this->assertStringContainsString('On Track', $queue);
        $this->assertStringContainsString('Due Soon', $queue);
        $this->assertStringContainsString('Overdue', $queue);
    }

    public function testAdminProcessesApprovedExportRequest(): void
    {
        $this->prepareInstalledPlugin();
        $customerId = $this->seedCustomer('Export', 'Customer', 'export-customer@example.com');
        $requestId = $this->seedSubmittedExportRequest(
            'export-customer@example.com',
            'Please generate my export.',
            'now',
            $customerId
        );
        $this->browserAdminLogin();

        $approved = $this->visit('/admin/index.php?cmd=gdpr_dsar_admin&action=approve&request_id=' . $requestId);
        $this->assertStringContainsString('approved', $approved);

        $processed = $this->visit('/admin/index.php?cmd=gdpr_dsar_admin&action=process&request_id=' . $requestId);
        $this->assertStringContainsString('No DSAR requests found for the selected filter.', $processed);

        $this->assertSame('completed', $this->requestStatus($requestId));
        $this->assertSame(1, $this->countAuditEvents($requestId, 'process_export'));

        $export = $this->latestExport($requestId);
        $this->assertNotNull($export);
        $this->assertFileExists($export['file_path']);
        $this->assertGreaterThan(0, (int)$export['file_size']);
        $this->assertSame(0, (int)$export['download_count']);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($export['file_path']));
        $this->assertNotFalse($zip->locateName('profile.json'));
        $this->assertStringContainsString('export-customer@example.com', (string)$zip->getFromName('profile.json'));
        $zip->close();

        @unlink($export['file_path']);
    }

    private function prepareInstalledPlugin(): void
    {
        $this->installCurrentPluginThroughInstaller(__FILE__);
        $this->disableDsarEmails();
        $this->resetDsarRequestTables();
    }

    private function visit(string $url): string
    {
        $this->browser->request('GET', HTTP_SERVER . $url);
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode(), $url);

        return $this->content();
    }

    private function content(): string
    {
        return (string)$this->browser->getResponse()->getContent();
    }

    private function disableDsarEmails(): void
    {
        TestDb::update(
            DB_PREFIX . 'configuration',
            ['configuration_value' => 'false'],
            'configuration_key IN (:customerEmails, :adminEmails)',
            [
                ':customerEmails' => 'GDPR_DSAR_SEND_CUSTOMER_EMAILS',
                ':adminEmails' => 'GDPR_DSAR_NOTIFY_ADMIN_NEW_REQUEST',
            ]
        );
    }

    private function resetDsarRequestTables(): void
    {
        foreach (['gdpr_dsar_exports', 'gdpr_dsar_audit_log', 'gdpr_dsar_requests'] as $table) {
            TestDb::pdo()->exec('DELETE FROM ' . DB_PREFIX . $table);
        }
    }

    private function seedSubmittedExportRequest(
        string $email = 'queue-test@example.com',
        string $notes = 'Please approve my export.',
        string $submittedModifier = 'now',
        int $customerId = 0
    ): int
    {
        $submittedAt = date('Y-m-d H:i:s', strtotime($submittedModifier));

        return TestDb::insert(DB_PREFIX . 'gdpr_dsar_requests', [
            'customers_id' => $customerId,
            'customer_email_snapshot' => $email,
            'request_type' => 'export',
            'status' => 'submitted',
            'request_source' => 'account',
            'request_notes' => $notes,
            'date_submitted' => $submittedAt,
            'last_updated' => $submittedAt,
        ]);
    }

    private function seedCustomer(string $firstname, string $lastname, string $email): int
    {
        $customerId = TestDb::insert(DB_PREFIX . 'customers', [
            'customers_gender' => 'm',
            'customers_firstname' => $firstname,
            'customers_lastname' => $lastname,
            'customers_dob' => '0001-01-01 00:00:00',
            'customers_email_address' => $email,
            'customers_nick' => '',
            'customers_default_address_id' => 0,
            'customers_telephone' => '555-0100',
            'customers_password' => password_hash('password', PASSWORD_DEFAULT),
            'customers_secret' => '',
            'customers_newsletter' => 0,
            'customers_group_pricing' => 0,
            'customers_email_format' => 'TEXT',
            'customers_authorization' => 0,
            'activation_required' => 0,
            'welcome_email_sent' => 1,
            'customers_referral' => '',
            'registration_ip' => '127.0.0.1',
            'last_login_ip' => '127.0.0.1',
            'customers_paypal_payerid' => '',
            'customers_paypal_ec' => 0,
            'customers_whole' => 0,
        ]);

        TestDb::insert(DB_PREFIX . 'customers_info', [
            'customers_info_id' => $customerId,
            'customers_info_date_account_created' => date('Y-m-d H:i:s'),
            'global_product_notifications' => 0,
        ]);

        return $customerId;
    }

    private function requestStatus(int $requestId): ?string
    {
        $status = TestDb::selectValue(
            'SELECT status FROM ' . DB_PREFIX . 'gdpr_dsar_requests WHERE request_id = :requestId LIMIT 1',
            [':requestId' => $requestId]
        );

        return $status === null ? null : (string) $status;
    }

    private function countAuditEvents(int $requestId, string $actionKey): int
    {
        return (int) TestDb::selectValue(
            'SELECT COUNT(*) FROM ' . DB_PREFIX . 'gdpr_dsar_audit_log WHERE request_id = :requestId AND action_key = :actionKey',
            [
                ':requestId' => $requestId,
                ':actionKey' => $actionKey,
            ]
        );
    }

    private function latestExport(int $requestId): ?array
    {
        return TestDb::selectOne(
            'SELECT export_id, file_path, file_size, download_count FROM ' . DB_PREFIX . 'gdpr_dsar_exports WHERE request_id = :requestId ORDER BY export_id DESC LIMIT 1',
            [':requestId' => $requestId]
        );
    }
}
