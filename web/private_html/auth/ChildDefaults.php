<?php
/**
 * ============================================================================
 * 🧒 SIGNula - What is different for under-18s (#170, block 7)
 * ============================================================================
 *
 * The ONE filter for profile details that leave SIGNula: no surname and no
 * photo for an under-18. Used by the app claims (ID token, userinfo, SAML),
 * partner exports and pictures. Everything here does nothing while the age
 * rule is off. While it is on, an account never asked its age counts as a
 * child (AgeRule::isChild()).
 *
 * The e-mail address is still given: an app needs it, and it may contain a
 * surname. SIGNula cannot tell, and cannot tell when somebody typed their
 * surname into another box either.
 *
 * @package    SIGNula
 * PHP Version: 8.3+
 * ============================================================================
 */

declare(strict_types=1);

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    exit('Direct access forbidden');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'AgeRule.php';

final class ChildDefaults
{
    /** Is this account treated as a child's just now? */
    public static function applies(?int $userID): bool
    {
        if ($userID === null || !AgeRule::isOn() || !AgeRule::ready()) {
            return false;
        }
        $row = Database::fetchOne("SELECT ageStatus, childUntil FROM tblUsers WHERE userID = ?", [$userID], 'i');

        return $row !== null && AgeRule::isChild($row, new DateTimeImmutable('today'));
    }

    /**
     * A tblUsers row as apps and partners may see it. For an under-18 the
     * surname and photo are emptied, and the display name (which may hold the
     * surname) is replaced by the first name, or else the username.
     *
     * @param array<string,mixed> $user with whichever of firstName, lastName,
     *        displayName, username, profilePicture the caller read. Read
     *        lastName whenever a name or username is read.
     * @return array<string,mixed>
     */
    public static function userForApps(?int $userID, array $user): array
    {
        if (!self::applies($userID)) {
            return $user;
        }
        $surname = self::plain((string) ($user['lastName'] ?? ''));

        // Drop the surname from the first-name box, word by word
        $words = preg_split('/\s+/u', trim((string) ($user['firstName'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = implode(' ', array_filter($words, static fn (string $w): bool => self::plain($w) !== $surname));

        // A username with the surname in it is left out altogether
        $username = (string) ($user['username'] ?? '');
        if (mb_strlen($surname) > 1 && str_contains(self::plain($username), $surname)) {
            $username = '';
        }

        $user['firstName'] = $first;
        $user['lastName'] = '';
        $user['username'] = $username;
        $user['displayName'] = $first !== '' ? $first : $username;
        $user['profilePicture'] = '';

        return $user;
    }

    /** A person's full name for a partner's list; only a first name for under-18s */
    public static function partnerName(?int $userID, string $fullName): string
    {
        if (!self::applies($userID)) {
            return $fullName;
        }
        $user = self::userForApps($userID, Database::fetchOne(
            "SELECT firstName, lastName, username FROM tblUsers WHERE userID = ?",
            [$userID],
            'i'
        ) ?? []);

        return ($user['displayName'] ?? '') !== '' ? $user['displayName'] : 'User #' . $userID;
    }

    /** Lower case, letters and digits only, so "Van-Dyke" matches "vandyke" */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }
}
