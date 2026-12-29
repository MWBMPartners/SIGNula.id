<?php
/**
 * ============================================================================
 * 🍪 SIGNula Cookie Policy
 * ============================================================================
 * Information about cookies and tracking technologies
 *
 * @package    SIGNula
 * @subpackage Legal
 * @version    1.0.0
 * ============================================================================
 */

// Page configuration
$pageTitle = 'Cookie Policy - SIGNula';
$metaDescription = 'Learn about how SIGNula uses cookies and similar tracking technologies to improve your experience.';
$currentPage = '';
$ogImage = '/assets/images/og-legal.png';

// Include header component
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';

$lastUpdated = '2026-12-29';

// The lifetimes are read from the same settings the code uses, so they stay true
$duration = static function (int $seconds): string {
    foreach ([86400 => 'day', 3600 => 'hour', 60 => 'minute'] as $size => $unit) {
        if ($seconds >= $size && $seconds % $size === 0) {
            $n = intdiv($seconds, $size);
            return $n . ' ' . $unit . ($n === 1 ? '' : 's');
        }
    }
    return $seconds . ' seconds';
};
$visitorDays = (int) getSetting('consent.visitor_cookie.ttl_days', 365);

// EVERY cookie our code sets. Add, change or remove one in the code and change
// this list too (_tests/Integration/Pages/CookiesAndScriptsTest.php checks names).
// [name, set on, purpose, lifetime, extra]
$cookies = [
    ['SIGNULA_SESSION', 'signula.com and signula.id',
        'Keeps you signed in as you move between pages, and protects forms from being sent by another website.',
        $duration((int) getSetting('security.session.lifetime', 86400)) . ', renewed while you use the site'],
    ['signula_session', 'signula.id', 'Set only if you tick "Remember me" when signing in.',
        $duration((int) getSetting('security.session.remember_lifetime', 2592000))],
    ['mfa_trust_(your account number)', 'signula.id',
        'Set only if you tick "trust this device" at the second sign-in step.', '30 days'],
    [(string) getSetting('consent.visitor_cookie.name', 'SIGNULA_VID'), 'signula.com and signula.id',
        'A random number that lets us remember your cookie choices or your "do not sell or share" request. '
        . 'Set only when you save one, including when you refuse.',
        $duration(($visitorDays >= 1 ? $visitorDays : 365) * 86400)],
    ['SIGNULA_PARENT_ASK', 'signula.id',
        'Set only if you use a form that asks a parent for permission. Limits how often it can be used.', '30 days'],
    ['SIGNULA_AGE_WAIT', 'signula.id',
        'Set only if the age question shows you are too young to sign up. Stops the question being answered again straight away.',
        '24 hours'],
    ['SIGNULA_RECOVER', 'signula.id',
        'Set only on the emergency recovery page used by administrators. Protects its form.',
        'Until you close the browser'],
];

?>

<!-- ========================================================================
     LEGAL HERO SECTION
     ======================================================================== -->
<section class="bg-light py-5">
    <div class="container">
        <div class="row">
            <div class="col-lg-8 mx-auto text-center">
                <h1 class="display-4 fw-bold mb-3">
                    <i class="fas fa-cookie-bite me-3"></i>Cookie Policy
                </h1>
                <p class="lead text-secondary">
                    Last Updated: <?php echo $lastUpdated; ?>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================================
     COOKIE POLICY CONTENT
     ======================================================================== -->
<section class="section-padding">
    <div class="container">
        <div class="row">
            <!-- Content -->
            <div class="col-lg-10 mx-auto">
                <div class="legal-content">
                    <!-- Introduction -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">What Are Cookies?</h2>
                        <p>
                            Cookies are small text files that are placed on your device when you visit a website. They help websites remember your preferences, improve your experience, and provide analytics about how the site is used.
                        </p>
                        <p>
                            This Cookie Policy explains how SIGNula ("we," "us," or "our") uses cookies and similar tracking technologies on our website and services.
                        </p>
                    </section>

                    <!-- Our Cookies -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">The Cookies We Set</h2>
                        <p>
                            Every cookie we set is strictly necessary: it makes the site, signing in, or a choice you
                            made work. We set <strong>no analytics, advertising or preference cookies</strong>. If we add
                            any, we will list them here and ask for your consent first.
                        </p>
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                    <tr>
                                        <th>Cookie name</th>
                                        <th>Where</th>
                                        <th>Purpose</th>
                                        <th>Lifetime</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($cookies as [$name, $where, $purpose, $lifetime]): ?>
                                    <tr>
                                        <td><code><?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?></code></td>
                                        <td><?php echo htmlspecialchars($where, ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($purpose, ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td><?php echo htmlspecialchars($lifetime, ENT_QUOTES, 'UTF-8'); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- Managing Cookies -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">Managing Cookie Preferences</h2>

                        <h4 class="h5 mt-4 mb-3">On Our Website</h4>
                        <p>You can manage your cookie preferences by:</p>
                        <ul>
                            <li>Using <a href="/legal/consent">Cookie settings</a>, also linked at the foot of every page</li>
                            <li>Visiting your <a href="https://signula.id/settings/privacy">Privacy Settings</a> when logged in</li>
                        </ul>

                        <h4 class="h5 mt-4 mb-3">In Your Browser</h4>
                        <p>You can also control cookies through your browser settings:</p>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-body">
                                        <h6><i class="fab fa-chrome me-2"></i>Chrome</h6>
                                        <p class="small mb-0">
                                            Settings → Privacy and security → Cookies and other site data
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-body">
                                        <h6><i class="fab fa-firefox me-2"></i>Firefox</h6>
                                        <p class="small mb-0">
                                            Settings → Privacy & Security → Cookies and Site Data
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-body">
                                        <h6><i class="fab fa-safari me-2"></i>Safari</h6>
                                        <p class="small mb-0">
                                            Preferences → Privacy → Manage Website Data
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-body">
                                        <h6><i class="fab fa-edge me-2"></i>Edge</h6>
                                        <p class="small mb-0">
                                            Settings → Cookies and site permissions → Manage and delete cookies
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-warning mt-4">
                            <strong>Note:</strong> Blocking all cookies may affect the functionality of our website and prevent you from using certain features.
                        </div>
                    </section>

                    <!-- Other Tracking Technologies -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">Other Tracking Technologies</h2>

                        <h4 class="h5 mt-4 mb-3">Local Storage</h4>
                        <p>
                            Your browser can also keep small items that are not cookies and are not sent to us:
                            <code>cookie_consent</code> (that you answered the cookie banner), <code>signula_theme</code>
                            (light or dark, if you change it) and <code>signula_discount_code</code> (a discount code
                            you entered on the pricing page, until you close the tab).
                        </p>

                        <h4 class="h5 mt-4 mb-3">Web Beacons</h4>
                        <p>
                            We may use web beacons (also called "pixels") in our emails to track email opens and link clicks. This helps us understand email engagement and improve our communications.
                        </p>

                        <h4 class="h5 mt-4 mb-3">Server Logs</h4>
                        <p>
                            Our servers automatically log information including IP addresses, browser types, referring pages, and access times for security and analytics purposes.
                        </p>
                    </section>

                    <!-- Third-Party Cookies -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">Third-Party Cookies</h2>
                        <p>
                            Where an anti-robot check is switched on, forms protected by it load a script from Cloudflare
                            (Turnstile) or Google (reCAPTCHA), and that company may set its own cookies. It loads on no
                            other page. See the <a href="https://www.cloudflare.com/privacypolicy/" target="_blank" rel="noopener">Cloudflare</a>
                            and Google privacy policies.
                        </p>
                        <p>
                            When you link OAuth accounts (Google, Microsoft, Apple, etc.), those services may set their own cookies. We do not control these third-party cookies. Please review their privacy policies:
                        </p>
                        <ul>
                            <li><a href="https://policies.google.com/privacy" target="_blank" rel="noopener">Google Privacy Policy</a></li>
                            <li><a href="https://privacy.microsoft.com" target="_blank" rel="noopener">Microsoft Privacy Statement</a></li>
                            <li><a href="https://www.apple.com/privacy" target="_blank" rel="noopener">Apple Privacy Policy</a></li>
                            <li><a href="https://www.facebook.com/privacy" target="_blank" rel="noopener">Facebook Privacy Policy</a></li>
                        </ul>
                    </section>

                    <!-- Updates -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">Updates to This Policy</h2>
                        <p>
                            We may update this Cookie Policy from time to time to reflect changes in our practices or legal requirements. We will notify you of any material changes by updating the "Last Updated" date at the top of this page.
                        </p>
                    </section>

                    <!-- Contact -->
                    <section class="mb-5">
                        <h2 class="h3 mb-3">Questions?</h2>
                        <p>
                            If you have questions about our use of cookies, please contact us:
                        </p>
                        <div class="card">
                            <div class="card-body">
                                <p class="mb-2"><strong>Email:</strong> <a href="mailto:privacy@signula.com">privacy@signula.com</a></p>
                                <p class="mb-0"><strong>Contact Form:</strong> <a href="/contact?type=privacy">Privacy Inquiry</a></p>
                            </div>
                        </div>
                    </section>

                    <!-- Related Policies -->
                    <div class="card bg-light">
                        <div class="card-body">
                            <h5 class="card-title">Related Policies</h5>
                            <ul class="mb-0">
                                <li><a href="/legal/privacy">Privacy Policy</a> - How we handle your personal information</li>
                                <li><a href="/legal/terms">Terms of Service</a> - Terms for using our services</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<style>
.legal-content h2 {
    margin-top: 2rem;
    padding-top: 2rem;
    border-top: 2px solid var(--border-color);
}

.legal-content h2:first-child {
    margin-top: 0;
    padding-top: 0;
    border-top: none;
}

.accordion-button:not(.collapsed) {
    background-color: var(--bs-light);
    color: var(--text-primary);
}
</style>

<?php
// Include footer component
require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php';
?>
