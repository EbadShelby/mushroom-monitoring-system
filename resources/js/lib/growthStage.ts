export function formatGrowthDelta(delta?: number | null): string | null {
    if (delta === null || delta === undefined) {
        return null;
    }

    if (delta > 0) {
        return `+${delta.toFixed(1)} cm`;
    }

    if (delta < 0) {
        return `${delta.toFixed(1)} cm`;
    }

    return '0.0 cm';
}

export function formatCompactDelta(delta?: number | null): string | null {
    if (delta === null || delta === undefined) {
        return null;
    }

    if (delta > 0) {
        return `+${delta.toFixed(1)}`;
    }

    if (delta < 0) {
        return delta.toFixed(1);
    }

    return '0.0';
}

export function deltaToneClass(
    delta?: number | null,
    darkSurface = false,
): string {
    if (delta === null || delta === undefined) {
        return darkSurface ? 'text-slate-400' : 'text-muted-foreground';
    }

    if (delta > 0) {
        return darkSurface
            ? 'text-emerald-400'
            : 'text-emerald-600 dark:text-emerald-400';
    }

    if (delta < 0) {
        return darkSurface
            ? 'text-amber-400'
            : 'text-amber-600 dark:text-amber-400';
    }

    return darkSurface ? 'text-slate-400' : 'text-muted-foreground';
}

export function formatElapsedHours(hours?: number | null): string | null {
    if (hours === null || hours === undefined || hours < 0) {
        return null;
    }

    if (hours < 1) {
        return `${Math.max(1, Math.round(hours * 60))}m`;
    }

    if (hours < 24) {
        const rounded = Math.round(hours * 10) / 10;

        return `${Number.isInteger(rounded) ? rounded : rounded.toFixed(1)}h`;
    }

    const days = Math.floor(hours / 24);
    const remHours = Math.round(hours % 24);

    return remHours > 0 ? `${days}d ${remHours}h` : `${days}d`;
}
