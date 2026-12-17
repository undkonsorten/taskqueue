<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The TER upload fails if the versions in the two manifests do not match the tag
 */
#[CoversNothing]
final class VersionTest extends UnitTestCase
{
    #[Test]
    public function composerJsonAndExtEmconfDeclareTheSameVersion(): void
    {
        $composerJson = json_decode((string)file_get_contents(__DIR__ . '/../../../composer.json'), true, 512, JSON_THROW_ON_ERROR);

        // ext_emconf.php fills $EM_CONF[$_EXTKEY]
        $_EXTKEY = 'taskqueue';
        $EM_CONF = [];
        require __DIR__ . '/../../../ext_emconf.php';

        self::assertSame($EM_CONF[$_EXTKEY]['version'], $composerJson['extra']['typo3/cms']['version'] ?? null);
    }
}
