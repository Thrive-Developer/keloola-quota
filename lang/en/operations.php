<?php

return [
    'quota_exhausted' => 'Your organization has no available quota for this service.',
    'quota_unavailable' => 'Service quota is temporarily unavailable. Please retry using the same request ID.',
    'auth_required' => 'Please sign in again to continue.',
    'invalid_context' => 'The selected organization or service context is invalid.',
    'quota_forbidden' => 'You do not have permission to use this service.',
    'request_id_required' => 'Send one UUID request_id or Idempotency-Key and keep it unchanged when retrying.',
    'request_conflict' => 'This request ID was already used with different input or context.',
    'request_pending' => 'This request is still being processed or its result is being checked. Do not retry with a new request ID.',
    'request_finished' => 'This request ended without a saved result. Use a new request ID for a new attempt.',
];
