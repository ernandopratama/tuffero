<?php

namespace Tests\Unit;

use App\Services\StaffNotifier;
use PHPUnit\Framework\TestCase;

/** D-286: setiap peristiwa lonceng punya warna sendiri, tidak ada yang sama. */
class NotificationColorsTest extends TestCase
{
    public function test_every_bell_event_has_its_own_color(): void
    {
        $colors = json_decode((string) file_get_contents(__DIR__.'/../../resources/js/utils/notification-colors.json'), true, flags: JSON_THROW_ON_ERROR);
        // Peristiwa yang tidak bisa dimatikan staf, jadi tidak ada di StaffNotifier::EVENTS.
        $events = [...array_keys(StaffNotifier::EVENTS), 'access_changed', 'security_change', 'login_new_device', 'system', 'mention'];

        $this->assertEqualsCanonicalizing($events, array_keys($colors));
        $backgrounds = array_map(fn (array $pair) => strtoupper($pair[0]), $colors);
        $this->assertSameSize($colors, array_unique($backgrounds));
    }
}
