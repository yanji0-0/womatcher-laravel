import assert from 'node:assert/strict';
import test from 'node:test';

import { confirmedMatchesCsv, effectiveClassification, safeCsvFilename } from '../../resources/js/export.js';

test('effectiveClassification classifies manual confirmations as Matched regardless of score', () => {
    assert.equal(effectiveClassification({ sequence: '7654321', elb: '100000001', status: 'Confirmed', classification: 'Matched', finalMatchScore: 80 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654322', elb: '100000002', status: 'Needs Review', classification: 'Needs Review', finalMatchScore: 79.99 }), 'Needs Review');
    assert.equal(effectiveClassification({ sequence: '7654323', elb: '100000003', status: 'Confirmed', classification: 'Needs Review', manuallyConfirmed: true, finalMatchScore: 79.99 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654324', elb: '100000004', status: 'Confirmed', classification: 'Matched', manuallyConfirmed: true, finalMatchScore: 65 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654325', elb: '100000005', status: 'Confirmed', classification: 'Matched', manuallyConfirmed: true, finalMatchScore: 45 }), 'Matched');
    assert.equal(effectiveClassification({ sequence: '7654326', elb: null, status: 'Confirmed', manuallyConfirmed: true, finalMatchScore: 75 }), 'Needs Review');
});

test('confirmed match export includes automatic and manually confirmed pairs regardless of score', () => {
    const csv = confirmedMatchesCsv([
        { sequence: '7654321', elb: '100000001', status: 'Confirmed', classification: 'Matched', finalMatchScore: 80 },
        { sequence: '7654322', elb: '100000002', status: 'Confirmed', classification: 'Needs Review', manuallyConfirmed: true, finalMatchScore: 79.99 },
        { sequence: '7654325', elb: '100000005', status: 'Confirmed', classification: 'Matched', manuallyConfirmed: true, finalMatchScore: 65 },
        { sequence: '7654323', elb: '100000003', status: 'Needs Review', classification: 'Needs Review', finalMatchScore: 99 },
        { sequence: null, elb: '100000004', status: 'Confirmed', classification: 'Matched', finalMatchScore: 95 },
    ]);

    assert.equal(
        csv,
        '7-digit Sequence No.,9-digit ELB WO\n="7654321",="100000001"\n="7654322",="100000002"\n="7654325",="100000005"'
    );
});

test('export filename is sanitized and receives a csv extension', () => {
    assert.equal(safeCsvFilename('  maintenance:matches  '), 'maintenance-matches.csv');
    assert.equal(safeCsvFilename('approved.csv'), 'approved.csv');
    assert.equal(safeCsvFilename(''), 'confirmed-work-order-matches.csv');
});
