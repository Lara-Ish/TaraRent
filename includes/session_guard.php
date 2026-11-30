<?php
/**
 * RentConnect - Client Inactivity Timeout Modal (10m + 15s Warning) & Single-Device Session Guard
 * Include just before </body> in authenticated portals (admin_dashboard.php, tenant_portal.php).
 */
?>
<!-- Session Inactivity Timeout Warning Modal -->
<div id="rcSessionTimeoutOverlay" role="dialog" aria-modal="true" aria-labelledby="rcSessionTimeoutTitle" style="display:none;">
    <div class="rc-session-modal-card">
        <div class="rc-session-modal-icon" aria-hidden="true">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="10"></circle>
                <polyline points="12 6 12 12 16 14"></polyline>
            </svg>
        </div>
        <h3 id="rcSessionTimeoutTitle" class="rc-session-modal-title">Session Expiring Soon</h3>
        <p class="rc-session-modal-body">
            You have been inactive for 10 minutes. For your security, you will be automatically logged out in
            <span class="rc-session-countdown-pill"><span id="rcSessionCountdownNum">15</span> seconds</span>.
        </p>
        <div class="rc-session-modal-actions">
            <button type="button" id="rcStayLoggedInBtn" class="rc-session-btn rc-session-btn-primary">
                Stay Logged In
            </button>
            <button type="button" id="rcLogoutNowBtn" class="rc-session-btn rc-session-btn-secondary">
                Log Out Now
            </button>
        </div>
    </div>
</div>

<style>
#rcSessionTimeoutOverlay {
    position: fixed;
    inset: 0;
    z-index: 99999;
    background: rgba(34, 24, 16, 0.62);
    backdrop-filter: blur(4px);
    -webkit-backdrop-filter: blur(4px);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
}
#rcSessionTimeoutOverlay.is-open {
    display: flex !important;
}
.rc-session-modal-card {
    width: 100%;
    max-width: 420px;
    background: #fffdf9;
    border: 1px solid #e6dacb;
    border-radius: 18px;
    padding: 28px 24px 24px;
    box-shadow: 0 24px 60px rgba(34, 24, 16, 0.28);
    text-align: center;
    color: #2f261f;
    font-family: 'DM Sans', 'Inter', system-ui, -apple-system, sans-serif;
    animation: rcSessionPopIn 0.18s ease-out;
}
@keyframes rcSessionPopIn {
    from { opacity: 0; transform: scale(0.96) translateY(8px); }
    to { opacity: 1; transform: scale(1) translateY(0); }
}
.rc-session-modal-icon {
    width: 56px;
    height: 56px;
    margin: 0 auto 14px;
    border-radius: 50%;
    background: #fdf3e4;
    border: 1px solid #ecd6b7;
    color: #8b5a2b;
    display: flex;
    align-items: center;
    justify-content: center;
}
.rc-session-modal-title {
    margin: 0 0 10px;
    font-size: 1.2rem;
    font-weight: 700;
    color: #2f261f;
}
.rc-session-modal-body {
    margin: 0 0 22px;
    font-size: 0.94rem;
    line-height: 1.55;
    color: #5d5146;
}
.rc-session-countdown-pill {
    display: inline-block;
    font-weight: 700;
    color: #8b3a2b;
    background: #fbeae7;
    border: 1px solid #f2c8c0;
    padding: 1px 8px;
    border-radius: 999px;
    font-variant-numeric: tabular-nums;
}
.rc-session-modal-actions {
    display: flex;
    gap: 10px;
    justify-content: center;
    flex-wrap: wrap;
}
.rc-session-btn {
    flex: 1 1 145px;
    border-radius: 10px;
    padding: 11px 16px;
    font-size: 0.92rem;
    font-weight: 600;
    cursor: pointer;
    border: 1px solid transparent;
    transition: background-color 0.15s ease, transform 0.1s ease, border-color 0.15s ease;
}
.rc-session-btn:active {
    transform: scale(0.98);
}
.rc-session-btn-primary {
    background: #6b4423;
    color: #ffffff;
}
.rc-session-btn-primary:hover {
    background: #553419;
}
.rc-session-btn-secondary {
    background: #f6efe7;
    color: #4f4237;
    border-color: #dfd1c2;
}
.rc-session-btn-secondary:hover {
    background: #ece0d3;
}
</style>

<script>
(function () {
    'use strict';
    if (window.__rcSessionGuardInitialized) return;
    window.__rcSessionGuardInitialized = true;

    const IDLE_LIMIT_MS = 10 * 60 * 1000; // 10 minutes
    const WARNING_SECONDS = 15;          // 15-second countdown
    const POLL_INTERVAL_MS = 12000;      // 12-second single-device poll

    const overlay = document.getElementById('rcSessionTimeoutOverlay');
    const countdownEl = document.getElementById('rcSessionCountdownNum');
    const stayBtn = document.getElementById('rcStayLoggedInBtn');
    const logoutBtn = document.getElementById('rcLogoutNowBtn');

    let lastActivityMs = Date.now();
    let lastServerSyncMs = Date.now();
    let isWarningOpen = false;
    let isTerminating = false;
    let countdownRemaining = WARNING_SECONDS;
    let countdownTimerId = null;
    let idleCheckTimerId = null;
    let pollTimerId = null;
    let lastPollAttemptMs = 0;

    function forceRedirect(url) {
        if (isTerminating) return;
        isTerminating = true;
        clearTimers();
        window.location.replace(url || 'login.php');
    }

    function clearTimers() {
        if (countdownTimerId) {
            clearInterval(countdownTimerId);
            countdownTimerId = null;
        }
        if (idleCheckTimerId) {
            clearInterval(idleCheckTimerId);
            idleCheckTimerId = null;
        }
        if (pollTimerId) {
            clearInterval(pollTimerId);
            pollTimerId = null;
        }
    }

    function performInactivityLogout() {
        if (isTerminating) return;
        isTerminating = true;
        clearTimers();
        if (overlay) {
            overlay.classList.remove('is-open');
            overlay.style.display = 'none';
        }
        try {
            window.fetch('api/session_api.php?action=logout_inactivity', {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true
            }).catch(function () {}).finally(function () {
                window.location.replace('login.php?msg=inactivity');
            });
        } catch (e) {
            window.location.replace('login.php?msg=inactivity');
        }
    }

    function openWarningModal(initialSeconds) {
        if (isTerminating || isWarningOpen) return;
        isWarningOpen = true;
        countdownRemaining = Math.max(1, Math.min(WARNING_SECONDS, initialSeconds || WARNING_SECONDS));
        if (countdownEl) countdownEl.textContent = String(countdownRemaining);
        if (overlay) {
            overlay.style.display = 'flex';
            overlay.classList.add('is-open');
        }
        if (countdownTimerId) clearInterval(countdownTimerId);
        countdownTimerId = setInterval(function () {
            const elapsedAfterIdle = Date.now() - lastActivityMs - IDLE_LIMIT_MS;
            const remainingByClock = WARNING_SECONDS - Math.floor(elapsedAfterIdle / 1000);
            countdownRemaining = Math.min(countdownRemaining - 1, remainingByClock);
            if (countdownRemaining <= 0) {
                if (countdownEl) countdownEl.textContent = '0';
                performInactivityLogout();
                return;
            }
            if (countdownEl) countdownEl.textContent = String(countdownRemaining);
        }, 1000);
    }

    function closeWarningModal() {
        isWarningOpen = false;
        if (countdownTimerId) {
            clearInterval(countdownTimerId);
            countdownTimerId = null;
        }
        if (overlay) {
            overlay.classList.remove('is-open');
            overlay.style.display = 'none';
        }
    }

    function recordUserActivity() {
        if (isTerminating || isWarningOpen) return;
        const now = Date.now();
        lastActivityMs = now;
        // Silently sync active session timestamp to server every 60s during continuous activity
        if (now - lastServerSyncMs >= 60000) {
            lastServerSyncMs = now;
            sendKeepalive(false);
        }
    }

    async function sendKeepalive(fromModalButton) {
        if (isTerminating) return;
        if (fromModalButton && stayBtn) {
            stayBtn.disabled = true;
            stayBtn.textContent = 'Refreshing...';
        }
        try {
            const resp = await window.fetch('api/session_api.php?action=keepalive', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store'
            });
            if (resp.status === 401) {
                let redirectUrl = 'login.php';
                try {
                    const data = await resp.json();
                    if (data && data.redirect) redirectUrl = data.redirect;
                } catch (_) {}
                forceRedirect(redirectUrl);
                return;
            }
            lastActivityMs = Date.now();
            lastServerSyncMs = Date.now();
            if (fromModalButton) {
                closeWarningModal();
            }
        } catch (err) {
            if (fromModalButton) {
                lastActivityMs = Date.now();
                closeWarningModal();
            }
        } finally {
            if (fromModalButton && stayBtn) {
                stayBtn.disabled = false;
                stayBtn.textContent = 'Stay Logged In';
            }
        }
    }

    async function checkSessionStatus() {
        if (isTerminating) return;
        const now = Date.now();
        if (now - lastPollAttemptMs < 2000) return;
        lastPollAttemptMs = now;

        try {
            const resp = await originalFetch('api/session_api.php?action=check_session', {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store'
            });
            if (resp.status === 401) {
                let redirectUrl = 'login.php';
                try {
                    const data = await resp.json();
                    if (data && data.redirect) redirectUrl = data.redirect;
                } catch (_) {}
                forceRedirect(redirectUrl);
            }
        } catch (e) {
            // Transient offline/network glitch: do not log out locally; wait for next poll
        }
    }

    function evaluateIdleClock() {
        if (isTerminating) return;
        const idleMs = Date.now() - lastActivityMs;
        if (idleMs >= IDLE_LIMIT_MS + (WARNING_SECONDS * 1000)) {
            performInactivityLogout();
            return;
        }
        if (idleMs >= IDLE_LIMIT_MS && !isWarningOpen) {
            const secsLeft = WARNING_SECONDS - Math.floor((idleMs - IDLE_LIMIT_MS) / 1000);
            openWarningModal(Math.max(1, secsLeft));
        }
    }

    // Intercept fetch 401 responses with SESSION_REPLACED / INACTIVITY_TIMEOUT for instant kick-out
    const originalFetch = window.fetch.bind(window);
    window.fetch = async function (...args) {
        const response = await originalFetch(...args);
        if (response && response.status === 401 && !isTerminating) {
            const url = typeof args[0] === 'string' ? args[0] : (args[0] && args[0].url ? args[0].url : '');
            if (!url.includes('login_face_verify.php')) {
                try {
                    const cloned = response.clone();
                    const data = await cloned.json();
                    if (data && (data.code === 'SESSION_REPLACED' || data.code === 'INACTIVITY_TIMEOUT' || data.code === 'ACCOUNT_DEACTIVATED')) {
                        forceRedirect(data.redirect || 'login.php');
                    }
                } catch (_) {}
            }
        }
        return response;
    };

    if (stayBtn) {
        stayBtn.addEventListener('click', function () {
            sendKeepalive(true);
        });
    }
    if (logoutBtn) {
        logoutBtn.addEventListener('click', function () {
            isTerminating = true;
            clearTimers();
            window.location.href = 'logout.php';
        });
    }

    const activityEvents = ['mousemove', 'mousedown', 'keydown', 'scroll', 'touchstart', 'click'];
    activityEvents.forEach(function (evtName) {
        window.addEventListener(evtName, recordUserActivity, { passive: true });
    });

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            evaluateIdleClock();
            checkSessionStatus();
        }
    });
    window.addEventListener('focus', function () {
        evaluateIdleClock();
        checkSessionStatus();
    });

    idleCheckTimerId = setInterval(evaluateIdleClock, 1000);
    pollTimerId = setInterval(checkSessionStatus, POLL_INTERVAL_MS);
})();
</script>
