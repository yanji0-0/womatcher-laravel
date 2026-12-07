export function confirmedMatchesCsv(matches) {
    const rows = matches.filter((match) => match.classification === 'Matched' && match.status === 'Confirmed' && match.sequence && match.elb);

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
