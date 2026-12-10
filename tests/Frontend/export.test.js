import assert from 'node:assert/strict';
import test from 'node:test';

import {
    confirmedMatchExportRows,
    confirmedMatchesCsv,
    effectiveClassification,
    CSV_EXPORT_HEADERS,
    XLSX_EXPORT_HEADERS,
    safeCsvFilename,
    safeXlsxFilename,
} from '../../resources/js/export.js';

function matchedRecord({
    sequence = '0012345',
    elb = '001234567',
    score = 80,
    status = 'Confirmed',
    classification = 'Matched',
    manuallyConfirmed = false,
    sequenceMetadata = {},
    elbMetadata = {},
    ...overrides
} = {}) {
    return {
        sequence,
        elb,
        status,
        classification,
        finalMatchScore: score,
        manuallyConfirmed,
        sourceOccurrence: {
            sequence: { identifier: sequence, ...sequenceMetadata },
            elb: { identifier: elb, ...elbMetadata },
        },
        ...overrides,
    };
}

test('effectiveClassification classifies manual confirmations as Matched regardless of score', () => {
    assert.equal(effectiveClassification({ sequence: '7654321', elb: '100000001', status: 'Confirmed', classification: 'Matched', finalMatchScore: 80 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654322', elb: '100000002', status: 'Needs Review', classification: 'Needs Review', finalMatchScore: 79.99 }), 'Needs Review');
    assert.equal(effectiveClassification({ sequence: '7654323', elb: '100000003', status: 'Confirmed', classification: 'Needs Review', manuallyConfirmed: true, finalMatchScore: 79.99 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654324', elb: '100000004', status: 'Confirmed', classification: 'Matched', manuallyConfirmed: true, finalMatchScore: 65 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654325', elb: '100000005', status: 'Confirmed', classification: 'Matched', manuallyConfirmed: true, finalMatchScore: 45 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654326', elb: null, status: 'Confirmed', manuallyConfirmed: true, finalMatchScore: 75 }), 'Needs Review');
});

test('exports unique automatic and manually confirmed pairs with ELB-only metadata', () => {
    const rows = confirmedMatchExportRows([
        matchedRecord({
            sequence: '0001234',
            elb: '001234567',
            sequenceMetadata: {
                aircraftRegistration: 'SEQUENCE-AC',
                defectId: 'SEQUENCE-DEFECT',
                closingDate: '2026-01-02',
                closingStation: 'SEQ',
                state: 'SEQUENCE-STATE',
                esignDoc: 'SEQUENCE-ESIGN',
            },
            elbMetadata: {
                aircraftRegistration: 'ELB-AC',
                defectId: '0000731',
                closingDate: '2026-03-04',
                closingStation: 'ILO',
                state: 'CLOSED',
                esignDoc: '0000/ELB-+42',
            },
            sourceOccurrences: [{
                source: {
                    sequence: { identifier: '0001234' },
                    elb: {
                        identifier: '001234567',
                        aircraftRegistration: 'CONFLICTING OCCURRENCE',
                        defectId: 'CONFLICTING OCCURRENCE',
                        closingDate: '2026-02-01',
                        closingStation: 'MNL',
                        state: 'OPEN',
                        esignDoc: 'WRONG-OCCURRENCE-ESIGN',
                    },
                },
            }],
        }),
        matchedRecord({
            sequence: '0001235',
            elb: '001234568',
            score: 79.99,
            status: 'Confirmed',
            classification: 'Needs Review',
            manuallyConfirmed: true,
        }),
        matchedRecord({ sequence: '0001236', elb: '001234569', score: 100 }),
        matchedRecord({ sequence: '0001237', elb: '001234570', status: 'Needs Review', score: 99, classification: 'Needs Review' }),
        matchedRecord({ sequence: '0001243', elb: '001234576', status: 'Needs Review', classification: 'Needs Review', score: 70, manuallyConfirmed: true }),
        matchedRecord({ sequence: '0001238', elb: '001234571', status: 'Rejected', score: 100 }),
        matchedRecord({ sequence: '0001239', elb: '001234572', status: 'Unmatched', score: 100 }),
        matchedRecord({ sequence: '0001244', elb: '001234577', score: 79.99 }),
        matchedRecord({ sequence: '0001245', elb: '001234578', score: 100.01 }),
        matchedRecord({ sequence: '0001234', elb: '001234573' }),
        matchedRecord({ sequence: '0001240', elb: '001234567' }),
        matchedRecord({ sequence: 'invalid', elb: '001234574' }),
        matchedRecord({ sequence: '0001241', elb: 'invalid' }),
        matchedRecord({ sequence: '0001242', elb: '001234575', sourceOccurrence: null }),
    ]);

    assert.deepEqual(rows, [
        {
            sequence: '0001234',
            elb: '001234567',
            aircraftRegistration: 'ELB-AC',
            defectId: '0000731',
            closingDate: '2026-03-04',
            closingStation: 'ILO',
            state: 'CLOSED',
            esignDoc: '0000/ELB-+42',
        },
        {
            sequence: '0001235',
            elb: '001234568',
            aircraftRegistration: '',
            defectId: '',
            closingDate: '',
            closingStation: '',
            state: '',
            esignDoc: '',
        },
        {
            sequence: '0001236',
            elb: '001234569',
            aircraftRegistration: '',
            defectId: '',
            closingDate: '',
            closingStation: '',
            state: '',
            esignDoc: '',
        },
    ]);
});

test('exports confirmed pairs by Sequence No. ascending', () => {
    const rows = confirmedMatchExportRows([
        matchedRecord({ sequence: '7654323', elb: '100000003' }),
        matchedRecord({ sequence: '7000001', elb: '100000001' }),
        matchedRecord({ sequence: '7654321', elb: '100000002' }),
    ]);

    assert.deepEqual(rows.map((row) => row.sequence), [
        '7000001',
        '7654321',
        '7654323',
    ]);
});

test('fills missing match metadata from the selected extracted ELB record only', () => {
    const matches = [matchedRecord({
        sequence: '7654321',
        elb: '100000001',
        sequenceMetadata: { recordIndex: 0 },
        elbMetadata: { recordIndex: 1 },
    })];
    const records = [
        {
            woNumber: '7654321',
            aircraftRegistration: '7295',
            defectId: 'SEQ-DEFECT',
            closingDate: '2026-12-01',
            closingStation: 'CEB',
            state: 'CLOSED',
            esignDoc: 'SEQ-DOC',
        },
        {
            woNumber: '100000001',
            aircraftRegistration: '7295',
            defectId: 'ELB-DEFECT',
            closingDate: '2026-12-02',
            closingStation: 'ILO',
            state: 'CLOSED',
            esignDoc: 'ELB-DOC',
        },
    ];

    assert.deepEqual(confirmedMatchExportRows(matches, records), [{
        sequence: '7654321',
        elb: '100000001',
        aircraftRegistration: '7295',
        defectId: 'ELB-DEFECT',
        closingDate: '2026-12-02',
        closingStation: 'ILO',
        state: 'CLOSED',
        esignDoc: 'ELB-DOC',
    }]);
    assert.match(confirmedMatchesCsv(matches, records), /ELB-DEFECT/);
    assert.match(confirmedMatchesCsv(matches, records), /2026-12-02/);
    assert.match(confirmedMatchesCsv(matches, records), /CLOSED/);
});

test('does not fill ELB export metadata from the paired Sequence record', () => {
    const matches = [matchedRecord({
        sequence: '7654321',
        elb: '100000001',
        sequenceMetadata: { recordIndex: 0 },
        elbMetadata: { recordIndex: 1 },
    })];
    const records = [
        {
            woNumber: '7654321',
            aircraftRegistration: 'SEQUENCE-AC',
            defectId: 'SEQUENCE-DEFECT',
            closingDate: '2026-12-01',
            closingStation: 'CEB',
            state: 'CLOSED',
            esignDoc: 'SEQUENCE-DOC',
        },
        { woNumber: '100000001' },
    ];

    assert.deepEqual(confirmedMatchExportRows(matches, records), [{
        sequence: '7654321',
        elb: '100000001',
        aircraftRegistration: '',
        defectId: '',
        closingDate: '',
        closingStation: '',
        state: '',
        esignDoc: '',
    }]);
});

test('CSV export uses the exact eight-column order and preserves text safely for Excel', () => {
    const csv = confirmedMatchesCsv([
        matchedRecord({
            sequence: '0001234',
            elb: '001234567',
            elbMetadata: {
                aircraftRegistration: '=HYPERLINK("https://example.test","open")',
                defectId: '0000731',
                closingDate: '2026-03-04',
                closingStation: 'ILO',
                state: 'CLOSED',
                esignDoc: 'DOC-0001',
            },
        }),
    ]);

    assert.equal(csv.charCodeAt(0), 0xFEFF);
    assert.equal(csv.slice(1).split('\r\n')[0], CSV_EXPORT_HEADERS.join(','));
    assert.equal(
        csv.slice(1).split('\r\n')[1],
        '"=""0001234""","=""001234567""","=""=HYPERLINK(""""https://example.test"""",""""open"""")""","=""0000731""","=""2026-03-04""","=""ILO""","=""CLOSED""","=""DOC-0001"""'
    );
});

test('CSV and XLSX rows include selected ELB ESIGN DOC as the eighth column', () => {
    const matches = [matchedRecord({
        elbMetadata: {
            aircraftRegistration: 'RP-C001',
            defectId: '0000021',
            closingDate: '2026-12-01',
            closingStation: 'CEB',
            state: 'CLOSED',
            esignDoc: '=HYPERLINK("https://example.test","open")',
        },
    })];

    assert.deepEqual(confirmedMatchExportRows(matches), [{
        sequence: '0012345',
        elb: '001234567',
        aircraftRegistration: 'RP-C001',
        defectId: '0000021',
        closingDate: '2026-12-01',
        closingStation: 'CEB',
        state: 'CLOSED',
        esignDoc: '=HYPERLINK("https://example.test","open")',
    }]);
    assert.deepEqual(XLSX_EXPORT_HEADERS, CSV_EXPORT_HEADERS);
    assert.equal(CSV_EXPORT_HEADERS.length, 8);
    assert.equal(confirmedMatchesCsv(matches).slice(1).split('\r\n')[0], CSV_EXPORT_HEADERS.join(','));
    assert.match(confirmedMatchesCsv(matches), /HYPERLINK/);
});

test('export filename is sanitized and receives a csv extension', () => {
    assert.equal(safeCsvFilename('  maintenance:matches  '), 'maintenance-matches.csv');
    assert.equal(safeCsvFilename('approved.csv'), 'approved.csv');
    assert.equal(safeCsvFilename(''), 'confirmed-work-order-matches.csv');
    assert.equal(safeXlsxFilename('maintenance:matches.csv'), 'maintenance-matches.xlsx');
    assert.equal(safeXlsxFilename('approved'), 'approved.xlsx');
});
