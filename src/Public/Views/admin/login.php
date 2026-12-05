<?php

use XcVm\Core\Auth\Authenticator;
use XcVm\Core\Auth\AuthRepository;
use XcVm\Core\Auth\TwoFactor;
use XcVm\Core\Http\RequestManager;
use XcVm\Core\Http\RequestSecurity;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\NetworkUtils;
use XcVm\Domain\Security\BlocklistService;
use XcVm\Core\Reference\UiReference;
use XcVm\Core\Localization\Translator;
use XcVm\Infrastructure\Bootstrap\AdminScopeBootstrap;

RequestSecurity::sendHeaders();
RequestSecurity::enforceSameOrigin();

$rHues = UiReference::hues();

global $db, $rSettings, $rMobile, $rServers, $rProxyServers, $rDetect,
    $rTimeout, $rProtocol, $allServers, $rPermissions, $allowedLangs,
    $rServerError, $allServersHealthy, $updateRequired, $rUserInfo,
    $_STATUS, $customScript, $language;
$language = Translator::class;
AdminScopeBootstrap::hydrateAdminContext();

if (file_exists(TMP_PATH . '.migration.first')) {
    header('Location: setup');
}

if (!isset($_SESSION['hash'])) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // Bypass reCAPTCHA on rescue/setup access codes so admins can always get in.
    if (($rBypassRecaptcha = in_array(AuthRepository::getCurrentCode(), array('setup', 'rescue')))) {
        $rSettings['recaptcha_enable'] = false;
    }

    $rIP = NetworkUtils::getUserIP();

    if (Authenticator::loginFloodExceeded($rIP, intval($rSettings['login_flood'] ?? 15))) {
        BlocklistService::blockIP(array('ip' => $rIP, 'notes' => 'LOGIN FLOOD ATTACK'));

        exit();
    }

    // Where a completed sign-in goes: the access codes page on the setup code,
    // else the page the sign-in was asked from.
    $rContinue = AuthRepository::getCurrentCode() == 'setup' ? 'codes' : AdminHelpers::loginRedirectTarget(RequestManager::get('referrer'));
    $rReferrer = (string) (RequestManager::get('referrer') ?? '');
    $rTwoFactorStatus = null;
    $rRecovery = null;

    if (RequestManager::has('cancel_2fa')) {
        TwoFactor::cancel();
    }

    if (RequestManager::has('verify_2fa')) {
        // The second step of a sign-in its password started (TwoFactor::hold()).
        $rConfirm = TwoFactor::confirm('admin', (string) RequestManager::get('twofactor_code'));
        if ($rConfirm['status'] != STATUS_SUCCESS) {
            $rTwoFactorStatus = $rConfirm['status'];
        } elseif (!empty($rConfirm['recovery'])) {
            // A first setup: its recovery codes are shown once, below.
            $rRecovery = $rConfirm['recovery'];
        } else {
            header('Location: ' . $rContinue);

            exit();
        }
    } elseif (RequestManager::has('login')) {
        $rReturn = Authenticator::login(RequestManager::getAll(), $rBypassRecaptcha);
        $_STATUS = $rReturn['status'];

        if ($_STATUS == STATUS_SUCCESS) {
            header('Location: ' . $rContinue);

            exit();
        }
    }
    $rTwoFactor = $rRecovery === null ? TwoFactor::pending('admin') : null;

    // Both designs share the same sign-in form and authentication handling.
    $rBrand  = ($rSettings['server_name'] ?? '') ?: 'XC_VM';
    $rStatusMessages = [
        STATUS_FAILURE         => 'login_message_1',
        STATUS_INVALID_CODE    => 'login_message_2',
        STATUS_NOT_ADMIN       => 'login_message_3',
        STATUS_DISABLED        => 'login_message_4',
        STATUS_INVALID_CAPTCHA => 'login_message_5',
    ];
    $rYears = (date('Y') === '2025') ? '2025' : '2025–' . date('Y');
    $rRecaptcha = (bool)($rSettings['recaptcha_enable'] ?? false);
    $rCurrentLang = Translator::current();
    $rIsRtl       = Translator::isRtl($rCurrentLang);
    $rClassicLogin = UiReference::loginDesign($rSettings['login_design'] ?? null) === 'classic';
?>
    <!DOCTYPE html>
    <html lang="<?= htmlspecialchars($rCurrentLang, ENT_QUOTES); ?>" dir="<?= $rIsRtl ? 'rtl' : 'ltr'; ?>" data-login-design="<?= $rClassicLogin ? 'classic' : 'scifi'; ?>"<?= $rClassicLogin ? ' data-bs-theme="light"' : ''; ?>>

    <head>
        <meta charset="UTF-8">
        <title data-id="login"><?= htmlspecialchars($rBrand, ENT_QUOTES) ?> | <?= $language::get('login') ?></title>
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta name="robots" content="noindex,nofollow">
        <link rel="icon" type="image/x-icon" href="assets/img/favicon.ico">
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <?php if ($rClassicLogin): ?>
            <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Public+Sans:wght@400;500;600;700&display=swap">
            <link rel="stylesheet" href="assets/vendor/css/bootstrap.css">
            <link rel="stylesheet" href="assets/vendor/css/custom.css">
            <link rel="stylesheet" href="assets/xcvm/login-classic.css?v=3">
            <script src="assets/xcvm/login-theme.js?v=3"></script>
            <script defer src="https://cdn.jsdelivr.net/npm/@tsparticles/engine@4/tsparticles.engine.min.js"></script>
            <script defer src="https://cdn.jsdelivr.net/npm/@tsparticles/slim@4/tsparticles.slim.bundle.min.js"></script>
            <script defer src="assets/xcvm/login-particles.js?v=6"></script>
        <?php else: ?>
            <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Chakra+Petch:wght@400;500;600;700&family=Share+Tech+Mono&display=swap">
            <link rel="stylesheet" href="assets/xcvm/login.css?v=scifi-1">
        <?php endif; ?>
        <?php if ($rIsRtl): ?>
            <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700&display=swap">
            <link rel="stylesheet" href="assets/xcvm/rtl.css">
        <?php endif; ?>
    </head>

    <body>
        <?php if ($rClassicLogin): ?><div id="tsparticles" class="login-particles" aria-hidden="true"></div><?php endif; ?>
        <?php if (!$rClassicLogin): ?>
        <div class="background"></div>
        <div class="grid"></div>
        <?php endif; ?>

        <div class="page">
            <div class="stage">
                <section class="login-panel<?= $rClassicLogin ? ' card' : ''; ?>">
                    <?php if (!$rClassicLogin): ?><span class="panel-frame" aria-hidden="true"></span><?php endif; ?>

                    <div class="panel-logo">
                        <?php if ($rClassicLogin): ?>
                            <img class="panel-logo-image" src="assets/img/logo-topbar.png" alt="<?= htmlspecialchars($rBrand, ENT_QUOTES) ?>">
                        <?php else: ?>
                            <h1 class="panel-logo-main"><?= htmlspecialchars($rBrand, ENT_QUOTES) ?></h1>
                        <?php endif; ?>
                        <div class="panel-title"><?= $language::get('admin_access') ?></div>
                    </div>

                    <?php if (isset($_STATUS) && isset($rStatusMessages[$_STATUS])): ?>
                        <div class="panel-alert" role="alert">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="9" />
                                <path d="M12 8v5M12 16h.01" />
                            </svg>
                            <span><?= $language::get($rStatusMessages[$_STATUS]) ?></span>
                        </div>
                    <?php endif; ?>

                    <?php if ($rTwoFactor !== null || $rRecovery !== null): ?>
                        <?php require MAIN_HOME . 'Public/Views/layouts/login_2fa.php'; ?>
                    <?php else: ?>
                    <form id="loginForm" method="POST" action="./login">
                        <input type="hidden" name="referrer" value="<?= htmlspecialchars(RequestManager::get('referrer') ?? '', ENT_QUOTES) ?>">

                        <div class="form-group">
                            <?php if ($rClassicLogin): ?><label class="form-label" for="username"><?= $language::get('username'); ?></label><?php endif; ?>
                            <div class="input-wrapper">
                                <span class="input-icon user" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="12" cy="8" r="4" />
                                        <path d="M4 20c0-4 4-6 8-6s8 2 8 6" />
                                    </svg>
                                </span>
                                <input type="text" name="username" id="username" class="form-control" aria-label="<?= htmlspecialchars($language::get('username'), ENT_QUOTES) ?>" autocomplete="username" required autofocus
                                    placeholder="<?= htmlspecialchars($language::get('username'), ENT_QUOTES) ?>">
                            </div>

                            <?php if ($rClassicLogin): ?><label class="form-label" for="password"><?= $language::get('password'); ?></label><?php endif; ?>
                            <div class="input-wrapper">
                                <span class="input-icon password" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <rect x="5" y="11" width="14" height="9" rx="2" />
                                        <path d="M8 11V8a4 4 0 0 1 8 0v3" />
                                    </svg>
                                </span>
                                <input type="password" name="password" id="password" class="form-control" aria-label="<?= htmlspecialchars($language::get('password'), ENT_QUOTES) ?>" autocomplete="current-password" required
                                    placeholder="<?= htmlspecialchars($language::get('password'), ENT_QUOTES) ?>">

                                <button type="button" class="show-password" id="showPassword" aria-label="Show password">
                                    <svg class="eye-on" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12z" />
                                        <circle cx="12" cy="12" r="3" />
                                    </svg>
                                    <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 3l18 18" />
                                        <path d="M10.6 10.6a3 3 0 0 0 4.2 4.2" />
                                        <path d="M9.4 5.2A10 10 0 0 1 12 5c6.5 0 10 6 10 6a17 17 0 0 1-3.3 3.9M6.1 6.1A17 17 0 0 0 2 12s3.5 6 10 6a10 10 0 0 0 3.3-.5" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <?php if ($rRecaptcha): ?>
                            <div class="recaptcha-wrap">
                                <div class="g-recaptcha" id="verification" data-callback="recaptchaCallback" data-expired-callback="recaptchaExpired" data-sitekey="<?= htmlspecialchars($rSettings['recaptcha_v2_site_key'], ENT_QUOTES) ?>"></div>
                            </div>
                        <?php endif; ?>

                        <button class="login-button<?= $rClassicLogin ? ' btn btn-primary w-100' : ''; ?>" type="submit" id="login_button" name="login" <?= $rRecaptcha ? 'disabled' : '' ?>>
                            <?= $language::get('login') ?>
                            <span class="arrow">→</span>
                        </button>
                    </form>
                    <?php endif; ?>

                    <span class="panel-divider" aria-hidden="true"></span>

                    <div class="panel-foot">
                        &copy; <?= $rYears ?> <?= AdminHelpers::getAttribution() ?>
                    </div>
                </section>

                <?php if (!$rClassicLogin): ?>
                <div class="panel-glow" aria-hidden="true">
                    <span class="g-left"></span>
                    <span class="g-top"></span>
                    <span class="g-bl"></span>
                    <span class="g-blh"></span>
                    <span class="g-br"></span>
                    <span class="g-brh"></span>
                    <span class="g-ticks"><i></i><i></i><i></i><i></i></span>
                    <span class="g-plus p1"></span>
                    <span class="g-plus p2"></span>

                    <span class="g-tl"></span>
                    <span class="g-tr"></span>
                    <span class="e e-topl"></span>
                    <span class="e e-topr"></span>
                    <span class="e e-lv1"></span>
                    <span class="e e-rv1"></span>
                    <span class="e e-rv2"></span>
                    <span class="e e-botl"></span>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <script>
            (function() {
                "use strict";

                var password = document.getElementById("password");
                var showPassword = document.getElementById("showPassword");

                if (password && showPassword) {
                    showPassword.addEventListener("click", function() {
                        var reveal = password.type === "password";
                        password.type = reveal ? "text" : "password";
                        showPassword.classList.toggle("revealed", reveal);
                        showPassword.setAttribute("aria-label", reveal ? "Hide password" : "Show password");
                    });
                }
            })();
        </script>

        <?php if ($rRecaptcha): ?>
            <script src="https://www.google.com/recaptcha/api.js" async defer></script>
            <script>
                function recaptchaCallback() {
                    var b = document.getElementById('login_button');
                    if (b) {
                        b.disabled = false;
                    }
                }

                function recaptchaExpired() {
                    var b = document.getElementById('login_button');
                    if (b) {
                        b.disabled = true;
                    }
                }
            </script>
        <?php endif; ?>
    </body>

    </html>
<?php
} else {
    header('Location: dashboard');

    exit();
}
