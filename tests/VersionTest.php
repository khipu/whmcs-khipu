<?php

use KhipuWhmcs\Version;
use PHPUnit\Framework\TestCase;

class VersionTest extends TestCase
{
    public function testUserAgentCarriesThePluginVersion()
    {
        $this->assertSame('khipu-api-php-client/3.0|whmcs-khipu/' . Version::PLUGIN, Version::USER_AGENT);
    }

    public function testVersionIsSemantic()
    {
        $this->assertRegExp('/^\d+\.\d+\.\d+$/', Version::PLUGIN);
    }

    /**
     * @dataProvider documents
     */
    public function testDocumentsStateThePluginVersion($path, $label)
    {
        $this->assertStringContainsString($label . ' ' . Version::PLUGIN, file_get_contents(__DIR__ . '/../' . $path));
    }

    public function documents()
    {
        return array(
            'README' => array('README.md', '**Versión:**'),
            'merchant manual' => array('docs/manual-comercio.md', '**Versión:**'),
            'technical manual' => array('docs/technical-manual.md', '**Version:**'),
        );
    }
}
