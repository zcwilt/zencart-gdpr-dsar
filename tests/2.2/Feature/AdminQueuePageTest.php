<?php
declare(strict_types=1);

namespace Tests\PluginLocal\GdprDsar\V22\Feature;

use Tests\Support\Traits\PluginLocalTestConcerns;
use Tests\Support\zcFeatureTestCaseAdmin;

class AdminQueuePageTest extends zcFeatureTestCaseAdmin
{
    use PluginLocalTestConcerns;

    public function testAdminQueuePageLoads(): void
    {
        $this->installCurrentPluginThroughInstaller(__FILE__);
        $this->browserAdminLogin();

        $this->browser->request('GET', HTTP_SERVER . '/admin/index.php?cmd=gdpr_dsar_admin');

        $this->assertStringContainsString(
            'GDPR / DSAR Request Queue',
            (string)$this->browser->getResponse()->getContent()
        );
    }
}
