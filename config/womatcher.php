<?php

return [
    'max_upload_kilobytes' => (int) env('WOM_MAX_UPLOAD_KILOBYTES', 25 * 1024),
    'max_match_records' => (int) env('WOM_MAX_MATCH_RECORDS', 5000),
    'max_description_characters' => (int) env('WOM_MAX_DESCRIPTION_CHARACTERS', 5000),
    'date_search_window_days' => (int) env('WOM_DATE_SEARCH_WINDOW_DAYS', 2),
    'description_similarity_threshold' => (float) env('WOM_DESCRIPTION_SIMILARITY_THRESHOLD', 78),
    'reference_data_path' => env('WOM_REFERENCE_DATA_PATH', storage_path('app/private/reference/womatcher_reference_data.json')),
    'user_signs_path' => env('WOM_USER_SIGNS_PATH'),
    'processing_requests_per_minute' => (int) env('WOM_PROCESSING_REQUESTS_PER_MINUTE', 30),
];
