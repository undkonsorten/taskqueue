<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use Undkonsorten\Taskqueue\Controller\TaskController;

#[CoversNothing]
final class BackendModulesTest extends UnitTestCase
{
    /**
     * @return array<string,mixed>
     */
    private function module(): array
    {
        $modules = require __DIR__ . '/../../../Configuration/Backend/Modules.php';
        return $modules['taskqueue'];
    }

    #[Test]
    public function dashboardIsTheDefaultActionOfTheModule(): void
    {
        $actions = $this->module()['controllerActions'][TaskController::class];

        // Extbase backend modules start with the first listed action
        self::assertSame('dashboard', $actions[0]);
    }

    #[Test]
    public function allViewsOfTheSwitchAreRegistered(): void
    {
        $actions = $this->module()['controllerActions'][TaskController::class];

        foreach (['dashboard', 'list', 'search', 'show'] as $action) {
            self::assertContains($action, $actions);
        }
    }

    #[Test]
    public function everyRegisteredActionExistsOnTheController(): void
    {
        foreach ($this->module()['controllerActions'][TaskController::class] as $action) {
            self::assertTrue(method_exists(TaskController::class, $action . 'Action'), $action . 'Action is missing');
        }
    }
}
