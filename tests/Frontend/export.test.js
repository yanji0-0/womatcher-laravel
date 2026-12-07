import assert from 'node:assert/strict';
import test from 'node:test';

import { confirmedMatchesCsv, safeCsvFilename } from '../../resources/js/export.js';

test('confirmed match export contains exactly two identifier columns', () => {
    const csv = confirmedMatchesCsv([
        { sequence: '7654321', elb: '100000001', status: 'Confirmed', classification: 'Matched', finalMatchScore: 80 },
        { sequence: '7654322', elb: '100000002', status: 'Confirmed', classification: 'Needs Review', finalMatchScore: 79.99 },
        { sequence: '7654323', elb: '100000003', status: 'Needs Review', classification: 'Needs Review', finalMatchScore: 99 },
        { sequence: null, elb: '100000004', status: 'Confirmed', classification: 'Matched', finalMatchScore: 95 },
    ]);

    assert.equal(csv, '7-digit Sequence No.,9-digit ELB WO\n="7654321",="100000001"');
});

test('export filename is sanitized and receives a csv extension', () => {
    assert.equal(safeCsvFilename('  maintenance:matches  '), 'maintenance-matches.csv');
    assert.equal(safeCsvFilename('approved.csv'), 'approved.csv');
    assert.equal(safeCsvFilename(''), 'confirmed-work-order-matches.csv');
});
