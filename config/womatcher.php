<?php

return [
    'max_upload_kilobytes' => (int) env('WOM_MAX_UPLOAD_KILOBYTES', 25 * 1024),
    'max_match_records' => (int) env('WOM_MAX_MATCH_RECORDS', 5000),
    'max_description_characters' => (int) env('WOM_MAX_DESCRIPTION_CHARACTERS', 5000),
    'processing_requests_per_minute' => (int) env('WOM_PROCESSING_REQUESTS_PER_MINUTE', 30),
];
