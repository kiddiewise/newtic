// Pure helpers shared by browser feedback and Node regression tests.
// A redirect or success flash is not evidence of a fiscal document.
export function postOutcome({success = false, failure = false} = {}) {
    if (failure) return 'review';
    if (success) return 'acknowledged';
    return 'unknown';
}
export function freshPending(value, now = Date.now()) {
    return value?.kind === 'post' && Number.isFinite(value.at)
        && value.at <= now && now - value.at <= 180000;
}
export function isPdfResponse(ok, type, signature, size) {
    return ok === true && typeof type === 'string'
        && type.split(';')[0].trim().toLowerCase() === 'application/pdf'
        && Number.isFinite(size) && size >= 5 && signature === '%PDF-';
}
export function ordinaryClick(event) {
    return !event.defaultPrevented && event.button === 0
        && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
}
