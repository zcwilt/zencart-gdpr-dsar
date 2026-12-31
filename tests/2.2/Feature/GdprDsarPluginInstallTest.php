<?php
declare(strict_types=1);

namespace Tests\PluginLocal\GdprDsar\V22\Feature;

use Tests\Support\Traits\PluginLocalTestConcerns;
use Tests\Support\zcFeatureTestCaseAdmin;

class GdprDsarPluginInstallTest extends zcFeatureTestCaseAdmin
{
    use PluginLocalTestConcerns;

    public function testInstallPluginAndOpenAdminQueue(): void
    {
        $this->browserAdminLogin();
        $this->installCurrentPluginToFilesystem(__FILE__);
        $this->visit('/admin/index.php?cmd=plugin_manager');

        $confirm = $this->visit('/admin/index.php?cmd=plugin_manager&page=1&colKey=gdpr-dsar&action=install');
        $this->assertStringContainsString('GDPR / DSAR Manager', $confirm);

        $form = $this->browser->getCrawler()->filter('form[name="plugininstall"]')->form();
        $version = (string)($form->getPhpValues()['version'] ?? '');
        $this->assertNotSame('', $version, 'Expected plugin-install form to include a selected version.');
        $this->browser->submit($form);
        $this->assertStringContainsString('Version Installed:</strong> ' . $version, $this->content());

        $queue = $this->visit('/admin/index.php?cmd=gdpr_dsar_admin');
        $this->assertStringContainsString('GDPR / DSAR Request Queue', $queue);

        $confirm = $this->visit('/admin/index.php?cmd=plugin_manager&page=1&colKey=gdpr-dsar&action=uninstall');
        $this->assertStringContainsString('Are you sure you want to uninstall this plugin?', $confirm);

        $this->browser->submit($this->browser->getCrawler()->filter('form[name="pluginuninstall"]')->form());
        $this->assertStringContainsString('action=install', $this->content());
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
}
