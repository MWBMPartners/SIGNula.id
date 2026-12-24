<?php
/**
 * The old admin migration page is no longer used. Global admins are managed on
 * /admin/users/, which checks who you are itself. This file stays so that an
 * upload over an older copy replaces it.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 */

header('Location: /admin/users/', true, 302);
exit;
