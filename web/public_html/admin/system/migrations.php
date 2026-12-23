<?php
/**
 * The old migration page. Its action endpoint refused every request, so it has
 * been replaced by /admin/database-updates, which checks who you are itself.
 *
 * Copyright © 2025-2026 MWBM Partners Ltd (t/a MWservices). All rights reserved.
 */

header('Location: /admin/database-updates', true, 302);
exit;
