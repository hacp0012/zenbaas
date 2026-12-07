import Prism from '@/lib/prism-init';
import 'prismjs/components/prism-markup-templating';
import 'prismjs/components/prism-php';
import 'prismjs/components/prism-json';
import 'prismjs/components/prism-javascript';
import 'prismjs/components/prism-typescript';
import 'prismjs/components/prism-bash';
import 'prismjs/components/prism-dart';
import 'prismjs/components/prism-yaml';
import 'prismjs/components/prism-markdown';

Prism.languages.dotenv = {
    comment: {
        pattern: /(^|\s)#.*/m,
        lookbehind: true,
        greedy: true,
    },
    keyword: {
        pattern: /(^[ \t]*)export(?=[ \t]+)/m,
        lookbehind: true,
    },
    property: {
        pattern:
            /(^[ \t]*(?:export[ \t]+)?)[A-Za-z_][A-Za-z0-9_.-]*(?=[ \t]*=)/m,
        lookbehind: true,
    },
    operator: /=/,
    string: [
        {
            pattern: /"(?:\\[\s\S]|[^"\\])*"/,
            greedy: true,
            inside: {
                variable:
                    /\$\{[A-Za-z_][A-Za-z0-9_]*\}|\$[A-Za-z_][A-Za-z0-9_]*/,
            },
        },
        {
            pattern: /'(?:\\[\s\S]|[^'\\])*'/,
            greedy: true,
        },
    ],
    boolean: /\b(?:true|false)\b/i,
    constant: /\bnull\b/i,
    number: /\b\d+(?:\.\d+)?\b/,
    variable: /\$\{[A-Za-z_][A-Za-z0-9_]*\}|\$[A-Za-z_][A-Za-z0-9_]*/,
};

Prism.languages.env = Prism.languages.dotenv;

export default Prism;
