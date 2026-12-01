export interface JsFunctionValidationResult {
    ok: boolean;
    error: string | null;
    transformedCode: string | null;
}

const DEFAULT_MAX_CODE_BYTES = 131_072; // 128 KB

interface ForbiddenPattern {
    regex: RegExp;
    label: string;
}

const FORBIDDEN_PATTERNS: ForbiddenPattern[] = [
    { regex: /\bimport\s+[\s\S]*?\bfrom\b|\bimport\s+['"`]|\bimport\s*\(/, label: 'import' },
    { regex: /\brequire\s*\(/, label: 'require()' },
    { regex: /\bprocess\b/, label: 'process' },
    { regex: /\bchild_process\b/, label: 'child_process' },
    { regex: /\bworker_threads\b/, label: 'worker_threads' },
    { regex: /\bglobalThis\b/, label: 'globalThis' },
    { regex: /\bglobal\b/, label: 'global' },
    { regex: /\b__dirname\b/, label: '__dirname' },
    { regex: /\b__filename\b/, label: '__filename' },
    { regex: /\beval\s*\(/, label: 'eval()' },
    { regex: /\bnew\s+Function\s*\(|\bFunction\s*\(/, label: 'Function()' },
    { regex: /\.constructor\s*\.\s*constructor\b|\[\s*['"`]constructor['"`]\s*\]/, label: 'constructor escape' },
    { regex: /\bReflect\s*\.\s*construct\b/, label: 'Reflect.construct()' },
    { regex: /\bWebAssembly\b/, label: 'WebAssembly' },
];

interface StripResult {
    sanitized: string;
    exportDefaultOffsets: number[];
}

/**
 * Walk JS source code, blanking comments and string literal bodies with spaces while
 * preserving exact character offsets so we can safely inspect identifiers and locate
 * top-level `export default` without matching text inside comments or strings.
 */
function scanSource(code: string): StripResult {
    const chars = code.split('');
    const out = code.split('');
    const len = chars.length;

    let i = 0;
    let inSingle = false;
    let inDouble = false;
    let inTemplate = false;
    let inLineComment = false;
    let inBlockComment = false;
    let templateExprDepth = 0;

    while (i < len) {
        const ch = chars[i];
        const next = i + 1 < len ? chars[i + 1] : '';

        if (inLineComment) {
            if (ch === '\n') {
                inLineComment = false;
            } else {
                out[i] = ' ';
            }
            i++;
            continue;
        }

        if (inBlockComment) {
            if (ch === '*' && next === '/') {
                out[i] = ' ';
                out[i + 1] = ' ';
                inBlockComment = false;
                i += 2;
                continue;
            }
            if (ch !== '\n') {
                out[i] = ' ';
            }
            i++;
            continue;
        }

        if (inSingle) {
            if (ch === '\\' && i + 1 < len) {
                out[i] = ' ';
                out[i + 1] = ' ';
                i += 2;
                continue;
            }
            if (ch === "'") {
                inSingle = false;
            } else if (ch !== '\n') {
                out[i] = ' ';
            }
            i++;
            continue;
        }

        if (inDouble) {
            if (ch === '\\' && i + 1 < len) {
                out[i] = ' ';
                out[i + 1] = ' ';
                i += 2;
                continue;
            }
            if (ch === '"') {
                inDouble = false;
            } else if (ch !== '\n') {
                out[i] = ' ';
            }
            i++;
            continue;
        }

        if (inTemplate && templateExprDepth === 0) {
            if (ch === '\\' && i + 1 < len) {
                out[i] = ' ';
                out[i + 1] = ' ';
                i += 2;
                continue;
            }
            if (ch === '$' && next === '{') {
                templateExprDepth = 1;
                i += 2;
                continue;
            }
            if (ch === '`') {
                inTemplate = false;
            } else if (ch !== '\n') {
                out[i] = ' ';
            }
            i++;
            continue;
        }

        // Normal code (or inside ${...} of a template literal)
        if (ch === '/' && next === '/') {
            out[i] = ' ';
            out[i + 1] = ' ';
            inLineComment = true;
            i += 2;
            continue;
        }

        if (ch === '/' && next === '*') {
            out[i] = ' ';
            out[i + 1] = ' ';
            inBlockComment = true;
            i += 2;
            continue;
        }

        if (ch === "'") {
            inSingle = true;
            i++;
            continue;
        }

        if (ch === '"') {
            inDouble = true;
            i++;
            continue;
        }

        if (ch === '`') {
            inTemplate = true;
            i++;
            continue;
        }

        if (inTemplate && templateExprDepth > 0) {
            if (ch === '{') {
                templateExprDepth++;
            } else if (ch === '}') {
                templateExprDepth--;
            }
        }

        i++;
    }

    const sanitized = out.join('');
    const exportDefaultOffsets: number[] = [];
    const exportDefaultRegex = /\bexport\s+default\b/g;
    let match: RegExpExecArray | null;
    while ((match = exportDefaultRegex.exec(sanitized)) !== null) {
        exportDefaultOffsets.push(match.index);
    }

    return { sanitized, exportDefaultOffsets };
}

/**
 * Statically validate a JavaScript Web Function and transform its `export default`
 * handler into an evaluable expression returning the handler function.
 */
export function validateAndTransformJsFunction(
    code: string,
    maxCodeBytes: number = DEFAULT_MAX_CODE_BYTES,
): JsFunctionValidationResult {
    if (typeof code !== 'string' || code.trim() === '') {
        return {
            ok: false,
            error: 'Le code de la fonction JavaScript ne peut pas être vide.',
            transformedCode: null,
        };
    }

    const byteLength = Buffer.byteLength(code, 'utf8');
    if (byteLength > maxCodeBytes) {
        return {
            ok: false,
            error: `Le code JavaScript dépasse la taille maximale autorisée (${Math.round(maxCodeBytes / 1024)} Ko).`,
            transformedCode: null,
        };
    }

    const { sanitized, exportDefaultOffsets } = scanSource(code);

    for (const rule of FORBIDDEN_PATTERNS) {
        if (rule.regex.test(sanitized)) {
            return {
                ok: false,
                error: `Instruction JavaScript interdite par la politique de sécurité Zenbase : ${rule.label}`,
                transformedCode: null,
            };
        }
    }

    // Also block bracket-based constructor escapes on the raw source (since strings are blanked in sanitized)
    if (/\[\s*['"`]constructor['"`]\s*\]/.test(code)) {
        return {
            ok: false,
            error: 'Instruction JavaScript interdite par la politique de sécurité Zenbase : constructor escape',
            transformedCode: null,
        };
    }

    if (exportDefaultOffsets.length === 0) {
        return {
            ok: false,
            error: 'La fonction JavaScript doit exporter un gestionnaire par défaut : `export default async function (event, context) { ... }`.',
            transformedCode: null,
        };
    }

    if (exportDefaultOffsets.length > 1) {
        return {
            ok: false,
            error: 'La fonction JavaScript ne doit contenir qu\'un seul `export default`.',
            transformedCode: null,
        };
    }

    // Disallow named exports (only `export default` is supported)
    const withoutDefault = sanitized.replace(/\bexport\s+default\b/, '              ');
    if (/\bexport\b/.test(withoutDefault)) {
        return {
            ok: false,
            error: 'Seul `export default` est autorisé dans une Web Function JavaScript.',
            transformedCode: null,
        };
    }

    const exportOffset = exportDefaultOffsets[0];
    const matchAtOffset = /^export\s+default\b/.exec(code.slice(exportOffset));
    if (!matchAtOffset) {
        return {
            ok: false,
            error: 'Impossible d\'analyser la déclaration `export default`.',
            transformedCode: null,
        };
    }

    const replacement = '__zenbaseDefault =';
    const rewritten =
        code.slice(0, exportOffset) +
        replacement +
        code.slice(exportOffset + matchAtOffset[0].length);

    const transformedCode = `"use strict";\n(() => {\nlet __zenbaseDefault;\n${rewritten}\nreturn __zenbaseDefault;\n})()`;

    return {
        ok: true,
        error: null,
        transformedCode,
    };
}
