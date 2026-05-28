<?php
/**
 * Unit tests for source default configuration.
 */

namespace Coyote\Tests\Unit;

use Coyote\Config\ConfigLoader;
use PHPUnit\Framework\TestCase;

class DefaultConfigTest extends TestCase
{
    public function testDefaultConfigIncludesFirstBootNameserver(): void
    {
        $loader = new ConfigLoader();
        $config = $loader->load(__DIR__ . '/../../rootfs/opt/coyote/defaults/system.json');

        $this->assertSame(['1.1.1.1'], $config['system']['nameservers'] ?? null);
    }
}
