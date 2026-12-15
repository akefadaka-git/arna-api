<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Calendar\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use MaaleArna\Arna\Core\Localization\Calendar\EthiopianCalendar;
use MaaleArna\Arna\Core\Localization\Calendar\EthiopianDate;

final class CalendarEvent extends Model
{
    protected $table = 'calendar_events';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = ['*'];
    protected $appends = ['starts_on_ec', 'ends_on_ec', 'starts_at_ec', 'ends_at_ec'];

    protected $casts = [
        'all_day' => 'boolean',
        'starts_on' => 'date:Y-m-d',
        'ends_on' => 'date:Y-m-d',
        'starts_at' => 'immutable_datetime',
        'ends_at' => 'immutable_datetime',
        'recurrence_rule' => 'array',
        'version' => 'integer',
    ];

    /**
     * Calendar datetime columns are UTC-naive in MySQL. Do not let Eloquent
     * interpret their wall-clock values in the application timezone.
     */
    public function getStartsAtAttribute(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC');
    }

    public function setStartsAtAttribute(mixed $value): void
    {
        $this->attributes['starts_at'] = $this->utcNaiveDateTime($value);
    }

    public function getEndsAtAttribute(mixed $value): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }

        return new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
    }

    public function setEndsAtAttribute(mixed $value): void
    {
        $this->attributes['ends_at'] = $this->utcNaiveDateTime($value);
    }

    private function utcNaiveDateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $instant = $value instanceof \DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));

        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function getStartsOnEcAttribute(): ?array
    {
        return $this->ethiopianDatePayload($this->starts_on);
    }

    public function getEndsOnEcAttribute(): ?array
    {
        return $this->ethiopianDatePayload($this->ends_on);
    }

    public function getStartsAtEcAttribute(): ?array
    {
        return $this->ethiopianDateTimePayload($this->starts_at);
    }

    public function getEndsAtEcAttribute(): ?array
    {
        return $this->ethiopianDateTimePayload($this->ends_at);
    }

    private function ethiopianDateTimePayload(mixed $value): ?array
    {
        if ($this->all_day || $value === null) {
            return null;
        }

        $timezone = new DateTimeZone($this->timezone ?: 'Africa/Addis_Ababa');
        $instant = \DateTimeImmutable::createFromInterface($value)->setTimezone($timezone);
        $calendar = new EthiopianCalendar($timezone);
        $date = EthiopianDate::fromGregorian($instant, $calendar);

        return [
            'year' => $date->year,
            'month' => $date->month,
            'day' => $date->day,
            'iso' => $date->toIso(),
            'formatted_am' => $date->formatFull('am', $calendar),
            'formatted_en' => $date->formatFull('en', $calendar),
            'local_time' => $instant->format('H:i:s'),
            'ethiopian_time' => $calendar->toEthiopianTime($instant),
            'timezone' => $timezone->getName(),
        ];
    }

    private function ethiopianDatePayload(mixed $value): ?array
    {
        if (!$this->all_day || $value === null) {
            return null;
        }

        $timezone = new DateTimeZone($this->timezone ?: 'Africa/Addis_Ababa');
        $civilDate = new DateTimeImmutable($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value, $timezone);
        $date = EthiopianDate::fromGregorian($civilDate, new EthiopianCalendar($timezone));

        return [
            'year' => $date->year,
            'month' => $date->month,
            'day' => $date->day,
            'iso' => $date->toIso(),
            'formatted_am' => $date->formatFull('am', new EthiopianCalendar($timezone)),
            'formatted_en' => $date->formatFull('en', new EthiopianCalendar($timezone)),
        ];
    }

    public function attendees(): HasMany
    {
        return $this->hasMany(CalendarAttendee::class, 'event_id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(CalendarEventLink::class, 'event_id');
    }
}
