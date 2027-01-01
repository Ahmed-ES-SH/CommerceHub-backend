<?php

namespace App\Mail\Support;

use App\Support\FrontendUrl;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\HtmlString;

/**
 * How an email is written in one language (frontend build notes 23): its direction and fonts, its
 * dates, amounts and links, and the direction of the names and texts that keep their own.
 */
final readonly class MailPage
{
    public string $direction;

    /**
     * The side a line starts on. Mail apps ignore logical properties, so paddings and alignments name
     * the physical side.
     */
    public string $start;

    public string $end;

    public string $textFont;

    public string $headingFont;

    public string $lineHeight;

    public function __construct(public string $locale)
    {
        $isArabic = $locale === 'ar';

        $this->direction = $isArabic ? 'rtl' : 'ltr';
        $this->start = $isArabic ? 'right' : 'left';
        $this->end = $isArabic ? 'left' : 'right';
        $this->textFont = $isArabic ? "'Readex Pro', Tahoma, Arial, sans-serif" : "'Familjen Grotesk', Arial, sans-serif";
        $this->headingFont = $isArabic ? 'Lalezar, Tahoma, Arial, sans-serif' : "Anybody, 'Arial Black', Arial, sans-serif";
        $this->lineHeight = $isArabic ? '1.75' : '1.5';
    }

    public static function current(): self
    {
        return new self(app()->getLocale());
    }

    /**
     * `rtl` when the first letter is Arabic or Hebrew. Worked out here, because not every mail app
     * knows `dir="auto"`.
     */
    public static function directionOf(string $text): string
    {
        $startsRightToLeft = preg_match('/\p{L}/u', $text, $firstLetter) === 1
            && preg_match('/[\p{Arabic}\p{Hebrew}]/u', $firstLetter[0]) === 1;

        return $startsRightToLeft ? 'rtl' : 'ltr';
    }

    public function url(string $path): string
    {
        return FrontendUrl::to("/{$this->locale}{$path}");
    }

    public function money(int $minorUnits, string $currency): string
    {
        return Money::format($minorUnits, $currency, $this->locale);
    }

    /**
     * Without a time, because the email doesn't know the reader's time zone.
     */
    public function date(CarbonInterface $date): string
    {
        return $date->locale($this->locale)->isoFormat($this->locale === 'ar' ? 'D MMMM YYYY' : 'MMM D, YYYY');
    }

    /**
     * The first word of the name. A name in Arabic script stays whole: names like "عبد الرحمن" can't be cut.
     */
    public function greetingName(string $name): string
    {
        $name = trim($name);

        return preg_match('/\p{Arabic}/u', $name) === 1 ? $name : preg_split('/\s+/u', $name)[0];
    }

    /**
     * A translated sentence for HTML, escaped, with each value in an element of its own direction, so
     * the punctuation around it stays in place.
     *
     * @param  array<string, string>  $values  by placeholder name
     */
    public function line(string $key, array $values = []): HtmlString
    {
        $isolated = [];

        foreach ($values as $name => $value) {
            $isolated[":{$name}"] = '<span dir="'.self::directionOf($value).'">'.e($value).'</span>';
        }

        return new HtmlString(strtr(e(__($key)), $isolated));
    }
}
