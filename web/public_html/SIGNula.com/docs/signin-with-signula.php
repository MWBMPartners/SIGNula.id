<?php
/**
 * This guide is for signed-in people (owner decision, #162). It is on the
 * sign-in site, because a sign-in there cannot be seen from this website.
 */
header('X-Robots-Tag: noindex, nofollow');
header('Location: https://signula.id/api/docs/guides/?page=signin-with-signula', true, 302);
exit;
