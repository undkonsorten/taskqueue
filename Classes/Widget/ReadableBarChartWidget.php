<?php

declare(strict_types=1);

namespace Undkonsorten\Taskqueue\Widget;

use TYPO3\CMS\Dashboard\Widgets\BarChartWidget;

/**
 * Bar chart with axis labels and grid lines that are readable on light and dark backgrounds.
 *
 * The core picks these colours by guessing the colour scheme, which can leave pale labels on a light widget.
 */
class ReadableBarChartWidget extends BarChartWidget
{
    private const TICK_COLOR = '#767676';
    private const GRID_COLOR = 'rgba(128, 128, 128, 0.25)';

    #[\Override]
    public function getEventData(): array
    {
        $eventData = parent::getEventData();
        foreach (['x', 'y'] as $axis) {
            $eventData['graphConfig']['options']['scales'][$axis]['ticks']['color'] = self::TICK_COLOR;
            $eventData['graphConfig']['options']['scales'][$axis]['grid']['color'] = self::GRID_COLOR;
        }
        return $eventData;
    }
}
