// After a deploy, the old build's page chunks are deleted from the server.
// A tab that is still open on the old build then fails to load any page it
// has not opened yet, so menu links and buttons silently do nothing.
// When that happens, reload once so the browser picks up the new build.

const RELOAD_KEY = 'rbim:stale-build-reload-at';
const RELOAD_COOLDOWN_MS = 10000;

const CHUNK_ERROR_PATTERN = /Failed to fetch dynamically imported module|error loading dynamically imported module|Importing a module script failed|Unable to preload CSS|Loading (CSS )?chunk .* failed/i;

export function isStaleBuildError(error) {
    const message = typeof error === 'string' ? error : error?.message;

    return typeof message === 'string' && CHUNK_ERROR_PATTERN.test(message);
}

/**
 * Reload the page (optionally at a target path). Returns false without
 * reloading if a reload already happened moments ago, so a real outage can't
 * cause an endless reload loop.
 */
export function reloadForNewBuild(targetPath = null) {
    const now = Date.now();
    let lastReload = 0;

    try {
        lastReload = Number(window.sessionStorage.getItem(RELOAD_KEY)) || 0;
        window.sessionStorage.setItem(RELOAD_KEY, String(now));
    } catch {
        // sessionStorage unavailable (private mode); still reload once.
    }

    if (now - lastReload < RELOAD_COOLDOWN_MS) {
        return false;
    }

    if (targetPath && targetPath !== window.location.pathname + window.location.search + window.location.hash) {
        window.location.assign(targetPath);
    } else {
        window.location.reload();
    }

    return true;
}

export function installStaleBuildRecovery(router) {
    // Vite fires this when a preloaded chunk or its CSS can't be fetched.
    window.addEventListener('vite:preloadError', (event) => {
        if (reloadForNewBuild()) {
            event.preventDefault();
        }
    });

    // A route's page component failed to load: reload straight into that page.
    router.onError((error, to) => {
        if (isStaleBuildError(error)) {
            reloadForNewBuild(to?.fullPath ?? null);
        }
    });
}
