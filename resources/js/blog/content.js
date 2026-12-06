export const imageTypes = ['image/jpeg', 'image/png', 'image/webp'];

export function youtubeId(value) {
    try {
        const url = new URL(value);
        if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password || url.port) return null;
        const host = url.hostname.toLowerCase();
        let id;
        if (host === 'youtu.be') id = url.pathname.split('/')[1];
        else if (['youtube.com', 'www.youtube.com', 'm.youtube.com'].includes(host)) {
            const parts = url.pathname.split('/');
            id = url.pathname === '/watch' ? url.searchParams.get('v') : (['shorts', 'embed'].includes(parts[1]) ? parts[2] : null);
        }
        return /^[A-Za-z0-9_-]{11}$/.test(id || '') ? id : null;
    } catch {
        return null;
    }
}

export function validImage(file) {
    return imageTypes.includes(file.type) && file.size > 0 && file.size <= 5 * 1024 * 1024;
}

export async function readResponse(response) {
    const text = await response.text();
    let data;
    try { data = JSON.parse(text); } catch { data = null; }
    if (!response.ok || !data) {
        const errors = data?.errors;
        const message = response.status === 419 || response.status === 401
            ? 'Your session has expired. Keep this page open, sign in in another tab, then retry.'
            : response.status === 429
                ? 'Too many requests. Wait a minute, then retry. Your article is still here.'
            : response.status === 413
                ? 'The server rejected this image size. Choose an image up to 5 MB or contact your administrator.'
                : errors ? Object.values(errors).flat().join(' ') : data?.message;
        const error = new Error(message || 'The request failed. Your article is still here. Please retry.');
        error.fieldErrors = errors || {};
        throw error;
    }
    return data;
}

export function findUpload(doc, id) {
    let found = null;
    doc.descendants((node, pos) => {
        if (node.type.name === 'blogUpload' && node.attrs.uploadId === id) found = { node, pos };
    });
    return found;
}
