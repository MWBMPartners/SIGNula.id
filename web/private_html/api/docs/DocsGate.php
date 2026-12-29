<?php
/**
 * ============================================================================
 * 🔒 SIGNula — who may read the API documentation
 * ============================================================================
 *
 * The owner decided that the API documentation is read by SIGNED-IN people
 * only, and that the description of the older /api/v1 account API (which is not
 * offered to outside developers) is read by SIGNula administrators only. Every
 * file under web/public_html/api/docs/ asks here BEFORE it sends a byte.
 *
 * The description files themselves are kept in this folder, outside the web
 * root, so there is no address that serves them without this check.
 *
 * Copyright (c) 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 *
 * @package SIGNula
 * ============================================================================
 */

declare(strict_types=1);

if (!defined('SIGNULA_INIT')) {
    die('Direct access not permitted');
}

final class DocsGate
{
    /**
     * For a page a person looks at: a signed-out visitor is sent to sign in and
     * brought back. The age check and e-mail confirmation apply as they do on
     * every other signed-in page (Auth::requireAuth() does both).
     *
     * @param string $returnTo Same-site PATH (the sign-in page refuses full
     *                         addresses, so never pass getCurrentURL()).
     */
    public static function page(string $returnTo): void
    {
        self::privately();
        Auth::requireAuth($returnTo);
    }

    /**
     * For a file a program fetches (the OpenAPI text): answer with a status
     * code, never a redirect to an HTML sign-in page, and never with any of
     * the document.
     */
    public static function file(): void
    {
        self::privately();
        if (!Auth::isAuthenticated()) {
            self::refuse(401, 'sign_in_required');
        }
        if (Auth::requiresAgeCheck() || Auth::requiresEmailVerification()) {
            self::refuse(403, 'account_not_ready');
        }
    }

    /**
     * A SIGNula administrator, meaning the same test as Admin → Our own apps.
     * NOT the global isAdmin(): that is also true for a partner organisation's
     * team member, who is exactly the "outside developer" this keeps out.
     */
    public static function isSiteAdministrator(): bool
    {
        $userID = Auth::getCurrentUserID();
        if ($userID === null) {
            return false;
        }

        return Database::fetchOne(
            "SELECT userID FROM tblUsers WHERE userID = ? AND isSuperAdmin = 1 AND accountStatus = 'active'",
            [$userID],
            'i'
        ) !== null;
    }

    /** Signed-in content: never cached by anything shared, never indexed */
    private static function privately(): void
    {
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
    }

    private static function refuse(int $status, string $error): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $error]);
        exit;
    }
}
