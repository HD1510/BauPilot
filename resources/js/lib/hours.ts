/**
 * Stunden deutsch formatiert: „8,5", leere Anzeige statt 0 (wie im
 * bisherigen Excel-Blatt), auf Wunsch mit Vorzeichen.
 */
export function formatHours(
    value: number,
    options: { always?: boolean; signed?: boolean } = {},
): string {
    if (value === 0 && !options.always) {
        return '';
    }

    const text = Math.abs(value).toLocaleString('de-AT', {
        maximumFractionDigits: 2,
    });

    if (value < 0) {
        return `−${text}`;
    }

    return options.signed && value > 0 ? `+${text}` : text;
}

/** Eingabe „0,5" oder „0.5" → Zahl; leer oder Unsinn → 0. */
export function parseHours(text: string): number {
    const value = Number(text.trim().replace(',', '.'));

    return Number.isFinite(value) ? value : 0;
}

/**
 * Uhrzeit, wie man sie tippt — „7", „7:30", „730", „17.30" — als
 * „07:30". Leer bleibt leer; Unsinn ergibt null.
 */
export function normalizeClock(text: string): string | null {
    const value = text.trim();

    if (value === '') {
        return '';
    }

    const match =
        /^(\d{1,2})(?:[:.,h ]?(\d{2}))?$/.exec(value) ??
        /^(\d{2})(\d{2})$/.exec(value);

    if (!match) {
        return null;
    }

    const hours = Number(match[1]);
    const minutes = Number(match[2] ?? '0');

    if (hours > 23 || minutes > 59) {
        return null;
    }

    return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}
