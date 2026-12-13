<?php
/**
 * Church seasons the reports can be filtered to, worked out for any year.
 *
 * A season is named by the year it starts in:
 *   advent           Advent Sunday – 25 Dec
 *   epiphany         26 Dec – 6 Jan (the following year)
 *   advent-epiphany  Advent Sunday – 6 Jan (the two together)
 *
 * Advent Sunday is the fourth Sunday before Christmas Day, so it falls
 * between 27 Nov and 3 Dec. All dates are in the site's time zone.
 */
class QRCodeTracker_Seasons {

    const KINDS = [
        'advent'          => 'Advent',
        'advent-epiphany' => 'Advent + Epiphany',
        'epiphany'        => 'Epiphany',
    ];

    public static function advent_sunday($year) {
        $christmas = new DateTimeImmutable(sprintf('%04d-12-25', $year), wp_timezone());
        $weekday   = (int) $christmas->format('w'); // 0 = Sunday
        $back      = ($weekday === 0 ? 7 : $weekday) + 21;
        return $christmas->modify("-{$back} days");
    }

    /**
     * First and last day of a season, both at midnight local time.
     *
     * @return DateTimeImmutable[] [first day, last day]
     */
    public static function days($kind, $year) {
        $tz = wp_timezone();
        switch ($kind) {
            case 'advent':
                return [self::advent_sunday($year), new DateTimeImmutable(sprintf('%04d-12-25', $year), $tz)];
            case 'epiphany':
                return [new DateTimeImmutable(sprintf('%04d-12-26', $year), $tz), new DateTimeImmutable(sprintf('%04d-01-06', $year + 1), $tz)];
            case 'advent-epiphany':
                return [self::advent_sunday($year), new DateTimeImmutable(sprintf('%04d-01-06', $year + 1), $tz)];
        }
        return [null, null];
    }

    /**
     * "Advent 2026", or "Epiphany 2026/27" for a season that runs into January.
     */
    public static function name($kind, $year) {
        $label = self::KINDS[$kind] ?? '';
        return $kind === 'advent' ? "{$label} {$year}" : sprintf('%s %d/%02d', $label, $year, ($year + 1) % 100);
    }

    /**
     * The year of the latest season that has started: this year from Advent
     * Sunday on, otherwise last year (whose Epiphany may still be running).
     */
    public static function latest_year() {
        $today = new DateTimeImmutable('today', wp_timezone());
        $year  = (int) $today->format('Y');
        return $today >= self::advent_sunday($year) ? $year : $year - 1;
    }

    public static function is_kind($kind) {
        return isset(self::KINDS[$kind]);
    }
}
