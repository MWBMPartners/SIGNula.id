<?php
/**
 * 🔏 The "prove it is you" inputs for a form that changes MFA.
 *
 * Set $confirmId to something unique on the page before including this; the
 * handler passes both values to MFA::confirmChange().
 *
 * @package    SIGNula
 * @subpackage Layout
 */

if (!defined('SIGNULA_INIT')) {
    http_response_code(403);
    die('Direct access not permitted');
}
?>
<div class="mb-2 text-start">
    <label class="form-label small mb-1" for="password_<?php echo $confirmId; ?>">Your password</label>
    <input type="password" class="form-control form-control-sm" id="password_<?php echo $confirmId; ?>"
           name="password" autocomplete="current-password">
    <label class="form-label small mb-1 mt-1" for="mfa_code_<?php echo $confirmId; ?>">or a current authenticator or backup code</label>
    <input type="text" class="form-control form-control-sm" id="mfa_code_<?php echo $confirmId; ?>"
           name="mfa_code" inputmode="numeric" autocomplete="one-time-code">
</div>
