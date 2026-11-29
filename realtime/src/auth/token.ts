import { createHmac, timingSafeEqual } from 'node:crypto';
import type { RealtimeTokenClaims } from '../types.js';

function base64UrlEncode(input: Buffer | string): string {
    return Buffer.from(input)
        .toString('base64')
        .replace(/\+/g, '-')
        .replace(/\//g, '_')
        .replace(/=+$/g, '');
}

function base64UrlDecode(input: string): string {
    const pad = input.length % 4;
    const normalized = input.replace(/-/g, '+').replace(/_/g, '/') + (pad ? '='.repeat(4 - pad) : '');

    return Buffer.from(normalized, 'base64').toString('utf8');
}

export function signToken(claims: RealtimeTokenClaims, secret: string): string {
    const header = base64UrlEncode(JSON.stringify({ alg: 'HS256', typ: 'JWT' }));
    const payload = base64UrlEncode(JSON.stringify(claims));
    const sig = createHmac('sha256', secret).update(`${header}.${payload}`).digest();

    return `${header}.${payload}.${base64UrlEncode(sig)}`;
}

export function verifyClientToken(token: string, secret: string): RealtimeTokenClaims {
    if (!token || typeof token !== 'string') {
        throw new Error('Missing Realtime authentication token.');
    }

    const parts = token.split('.');

    if (parts.length !== 3) {
        throw new Error('Invalid Realtime token format.');
    }

    const [encodedHeader, encodedPayload, encodedSig] = parts;
    const expectedSig = base64UrlEncode(
        createHmac('sha256', secret).update(`${encodedHeader}.${encodedPayload}`).digest(),
    );

    const a = Buffer.from(expectedSig, 'utf8');
    const b = Buffer.from(encodedSig, 'utf8');

    if (a.length !== b.length || !timingSafeEqual(a, b)) {
        throw new Error('Invalid Realtime token signature.');
    }

    let decoded: unknown;
    try {
        decoded = JSON.parse(base64UrlDecode(encodedPayload));
    } catch {
        throw new Error('Malformed Realtime token payload.');
    }

    if (!decoded || typeof decoded !== 'object') {
        throw new Error('Malformed Realtime token payload.');
    }

    const claims = decoded as Partial<RealtimeTokenClaims>;
    const nowSec = Math.floor(Date.now() / 1000);

    if (typeof claims.exp !== 'number' || claims.exp <= nowSec) {
        throw new Error('Realtime token expired.');
    }

    if (typeof claims.app_id !== 'string' || !claims.app_id) {
        throw new Error('Realtime token missing app_id.');
    }

    return {
        iss: typeof claims.iss === 'string' ? claims.iss : 'zenbase',
        iat: typeof claims.iat === 'number' ? claims.iat : nowSec,
        exp: claims.exp,
        app_id: claims.app_id,
        role: claims.role === 'secret' ? 'secret' : 'public',
        user: claims.user ?? null,
        perms: {
            db: Boolean(claims.perms?.db),
            presence: Boolean(claims.perms?.presence),
            broadcast: Boolean(claims.perms?.broadcast),
            push: Boolean(claims.perms?.push),
            push_device_token:
                typeof claims.perms?.push_device_token === 'string' && claims.perms.push_device_token.trim() !== ''
                    ? claims.perms.push_device_token.trim()
                    : null,
            allowed_collections: Array.isArray(claims.perms?.allowed_collections)
                ? claims.perms.allowed_collections.filter((c): c is string => typeof c === 'string')
                : [],
            denied_collections: Array.isArray(claims.perms?.denied_collections)
                ? claims.perms.denied_collections.filter((c): c is string => typeof c === 'string')
                : [],
        },
        limits: {
            max_connections: Math.max(1, Number(claims.limits?.max_connections ?? 100)),
            max_payload_bytes: Math.max(1024, Number(claims.limits?.max_payload_bytes ?? 32_768)),
        },
        origins: Array.isArray(claims.origins)
            ? claims.origins.filter((o): o is string => typeof o === 'string')
            : [],
    };
}

export function isOriginAllowed(origin: string | undefined, claims: RealtimeTokenClaims): boolean {
    if (!origin || claims.role === 'secret' || claims.origins.length === 0) {
        return true;
    }

    if (claims.origins.includes('*')) {
        return true;
    }

    return claims.origins.includes(origin);
}

export function signInternalRequest(secret: string, timestamp: string, payload: string): string {
    return createHmac('sha256', secret).update(`${timestamp}.${payload}`).digest('hex');
}

export function verifyInternalRequest(
    secret: string,
    timestampHeader: string | undefined,
    signatureHeader: string | undefined,
    payload: string,
    toleranceSeconds: number,
): boolean {
    if (!timestampHeader || !signatureHeader) {
        return false;
    }

    const timestampNum = Number(timestampHeader);

    if (!Number.isFinite(timestampNum)) {
        return false;
    }

    const nowSec = Math.floor(Date.now() / 1000);

    if (Math.abs(nowSec - timestampNum) > toleranceSeconds) {
        return false;
    }

    const providedHex = signatureHeader.startsWith('sha256=')
        ? signatureHeader.slice(7)
        : signatureHeader;

    const expectedHex = signInternalRequest(secret, timestampHeader, payload);

    const a = Buffer.from(expectedHex, 'utf8');
    const b = Buffer.from(providedHex, 'utf8');

    return a.length === b.length && timingSafeEqual(a, b);
}
