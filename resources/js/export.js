export const SCORE_THRESHOLD = 80;

export const CSV_EXPORT_HEADERS = [
    '7-digit Sequence No.',
    '9-digit ELB WO',
    'AC_REG',
    'DEFECT_ID',
    'CLOSING_DATE',
    'CLOSING_STATION',
    'STATE',
    'ESIGN DOC',
];

export const XLSX_EXPORT_HEADERS = [...CSV_EXPORT_HEADERS];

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

export function confirmedMatchExportRows(matches, records = []) {
    const sequences = new Set();
    const elbs = new Set();
    const rows = [];

    const selectedRecord = (source, identifier) => {
        const indexedRecord = Number.isInteger(source?.recordIndex)
            ? records[source.recordIndex]
            : null;

        if ((indexedRecord?.woNumber ?? indexedRecord?.identifier) === identifier) {
            return indexedRecord;
        }

        return records.find((record) => (
            (record?.woNumber ?? record?.identifier) === identifier
        ));
    };

    const firstValue = (...values) => {
        const value = values.find((candidate) => (
            candidate !== null
            && candidate !== undefined
            && String(candidate).trim() !== ''
        ));

        return String(value ?? '');
    };

    for (const match of matches) {
        if (!match || match.status === 'Rejected') {
            continue;
        }

        const score = Number(match.finalMatchScore ?? match.score);
        const manuallyConfirmed = match.manuallyConfirmed === true && match.status === 'Confirmed';
        const automaticallyMatched = match.status === 'Confirmed'
            && match.classification === 'Matched'
            && Number.isFinite(score)
            && score >= SCORE_THRESHOLD
            && score <= 100;
        if (!manuallyConfirmed && !automaticallyMatched) {
            continue;
        }

        if (
            typeof match.sequence !== 'string'
            || !/^\d{7}$/.test(match.sequence)
            || typeof match.elb !== 'string'
            || !/^\d{9}$/.test(match.elb)
        ) {
            continue;
        }

        const occurrence = match.sourceOccurrence;
        const sequenceSource = occurrence?.sequence;
        const elbSource = occurrence?.elb;
        if (sequenceSource?.identifier !== match.sequence || elbSource?.identifier !== match.elb) {
            continue;
        }

        const elbRecord = selectedRecord(elbSource, match.elb);

        if (sequences.has(match.sequence) || elbs.has(match.elb)) {
            continue;
        }

        sequences.add(match.sequence);
        elbs.add(match.elb);
        rows.push({
            sequence: match.sequence,
            elb: match.elb,
            aircraftRegistration: firstValue(
                elbSource.aircraftRegistration,
                elbRecord?.aircraftRegistration,
                elbRecord?.aircraft,
                elbRecord?.ac,
            ),
            defectId: firstValue(elbSource.defectId, elbRecord?.defectId),
            closingDate: firstValue(
                elbSource.closingDate,
                elbRecord?.closingDate,
                elbRecord?.closingDateOriginal,
            ),
            closingStation: firstValue(elbSource.closingStation, elbRecord?.closingStation),
            state: firstValue(elbSource.state, elbRecord?.state),
            esignDoc: firstValue(elbSource.esignDoc, elbRecord?.esignDoc),
        });
    }

    return rows.sort((left, right) => (
        left.sequence.localeCompare(right.sequence)
        || left.elb.localeCompare(right.elb)
    ));
}

export function confirmedMatchesCsv(matches, records = []) {
    const rows = confirmedMatchExportRows(matches, records);
    const csvRows = rows.map((row) => [
        row.sequence,
        row.elb,
        row.aircraftRegistration,
        row.defectId,
        row.closingDate,
        row.closingStation,
        row.state,
        row.esignDoc,
    ].map(toExcelCsvCell).join(','));

    return `\uFEFF${CSV_EXPORT_HEADERS.join(',')}\r\n${csvRows.join('\r\n')}`;
}

function toExcelCsvCell(value) {
    const formula = `="${String(value ?? '').replace(/"/g, '""')}"`;

    return `"${formula.replace(/"/g, '""')}"`;
}

function safeExportFilename(value, extension) {
    let filename = String(value ?? '')
        .trim()
        .replace(/\.(?:csv|xlsx)$/i, '')
        .replace(/[<>:"/\\|?*\u0000-\u001F]/g, '-')
        .replace(/[. ]+$/g, '') || 'confirmed-work-order-matches';

    return `${filename}.${extension}`;
}

export function safeCsvFilename(value) {
    return safeExportFilename(value, 'csv');
}

export function safeXlsxFilename(value) {
    return safeExportFilename(value, 'xlsx');
}
