/** UI texts for scripts: the server embeds the "js.*" dictionary entries as JSON in the page. */
let messages = null;

function load() {
    if (messages === null) {
        try {
            messages = JSON.parse(document.getElementById('i18n-data')?.textContent ?? '{}');
        } catch (error) {
            messages = {};
        }
    }
    return messages;
}

function replace(text, params) {
    for (const [name, value] of Object.entries(params)) {
        text = text.replaceAll(`:${name}`, String(value));
    }
    return text;
}

/** Same rule as App\Core\PluralRules: pl "one|few|many", en "one|other". */
function pluralIndex(count) {
    const n = Math.abs(Math.trunc(count));
    if (document.documentElement.lang === 'pl') {
        if (n === 1) {
            return 0;
        }
        const lastDigit = n % 10;
        const lastTwo = n % 100;
        return lastDigit >= 2 && lastDigit <= 4 && (lastTwo < 12 || lastTwo > 14) ? 1 : 2;
    }
    return n === 1 ? 0 : 1;
}

/** Returns the text for a key with ":name" placeholders replaced; an unknown key is returned as is. */
export function t(key, params = {}) {
    return replace(load()[key] ?? key, params);
}

/** Plural text ("|"-separated forms) in the form for count; ":count" is filled in unless params sets it. */
export function tp(key, count, params = {}) {
    const forms = (load()[key] ?? key).split('|');
    const form = forms[Math.min(pluralIndex(count), forms.length - 1)];
    return replace(form, { count, ...params });
}
