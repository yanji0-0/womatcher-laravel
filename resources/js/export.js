export const SCORE_THRESHOLD = 80;

export function isManuallyConfirmed(match) {
    return Boolean(match && match.elb && (match.manuallyConfirmed === true || match.status === 'Confirmed'));
}

export function effectiveClassification(match) {
    if (!match || !match.elb) {
        return 'Needs Review';
    }

    if (isManuallyConfirmed(match)) {
        return 'Matched';
    }

    if (match.classification === 'Matched') {
        return 'Matched';
    }

    const failures = match?.evidence?.mandatoryFailures;
    const hasBlockingConflict = Array.isArray(failures) && failures.length > 0;
    const score = match.finalMatchScore ?? match.score;

    if (
        match.status !== 'Rejected'
        && match.classification !== 'Needs Review'
        && !hasBlockingConflict
        && score !== null
        && score !== undefined
        && Number.isFinite(Number(score))
        && Number(score) >= SCORE_THRESHOLD
    ) {
        return 'Matched';
    }

    return 'Needs Review';
}

export function confirmedMatchesCsv(matches) {
    const rows = matches.filter((match) => effectiveClassification(match) === 'Matched' && match.sequence && match.elb);

    return [
        '7-digit Sequence No.,9-digit ELB WO',
        ...rows.map((match) => `="${match.sequence}",="${match.elb}"`),
    ].join('\n');
}

export function safeCsvFilename(value) {
    let filename = String(value ?? '')
        .trim()
        .replace(/[<>:"/\\|?*\u0000-\u001F]/g, '-')
        .replace(/[. ]+$/g, '') || 'confirmed-work-order-matches';

    if (! filename.toLowerCase().endsWith('.csv')) {
        filename += '.csv';
    }

    return filename;
}
