<?php

namespace App\Support;

/**
 * A student's matriculation number, and the email address made from it.
 *
 * The university's matriculation number is two letters for the course, two digits for the year of intake and three
 * digits for the running number in that course: CB23120. The student's university mailbox is that number in lower
 * case at the student domain. That address is the default; the administrator can give a student another one instead
 * (CHOICE_OTHER), for a student who does not use the university mailbox.
 */
final class StudentEmail
{
    /** Two letters, then five digits. Compared after normalise(), so always upper case. */
    public const PATTERN = '/^[A-Z]{2}\d{5}$/';

    /** An example that passes, for hints and messages. */
    public const EXAMPLE = 'CB23120';

    /** The address is the one made from the matriculation number. */
    public const CHOICE_MATRIC = 'matric';

    /** The administrator typed another address. */
    public const CHOICE_OTHER = 'other';

    /** Trimmed and upper case; null when there is nothing. */
    public static function normalise(?string $matric): ?string
    {
        $matric = strtoupper(trim((string) $matric));

        return $matric === '' ? null : $matric;
    }

    public static function isValid(?string $matric): bool
    {
        $matric = self::normalise($matric);

        return $matric !== null && preg_match(self::PATTERN, $matric) === 1;
    }

    /** The address for a matriculation number. Only call it with a number that isValid(). */
    public static function for(string $matric): string
    {
        return strtolower((string) self::normalise($matric)).'@'.self::domain();
    }

    public static function domain(): string
    {
        return (string) config('collabspace.student_email_domain', 'adab.umpsa.edu.my');
    }

    /**
     * Which address a student account uses, for the form: the university one unless the account already has another.
     */
    public static function choiceFor(?string $matric, ?string $email): string
    {
        if ($email === null || $email === '' || ! self::isValid($matric)) {
            return self::CHOICE_MATRIC;
        }

        return strtolower($email) === self::for((string) $matric) ? self::CHOICE_MATRIC : self::CHOICE_OTHER;
    }

    /**
     * A student's address from the form: the typed one (lower case) when the administrator chose another address,
     * otherwise the one made from the matriculation number. Null when there is none to give.
     */
    public static function resolve(?string $matric, ?string $choice, mixed $typed): ?string
    {
        if ($choice === self::CHOICE_OTHER) {
            $typed = is_string($typed) ? strtolower(trim($typed)) : '';

            return $typed === '' ? null : $typed;
        }

        return self::isValid($matric) ? self::for((string) $matric) : null;
    }

    /** The message for a number in the wrong shape. */
    public static function formatMessage(): string
    {
        return 'Use the matriculation number as the university gives it: 2 letters and 5 digits, for example '.self::EXAMPLE.'.';
    }
}
