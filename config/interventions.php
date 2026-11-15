<?php

return [
    'max_per_project' => (int) env('INTERVENTIONS_MAX_PER_PROJECT', 60),
    'max_per_area' => (int) env('INTERVENTIONS_MAX_PER_AREA', 10),
    'ai_timeout' => (int) env('INTERVENTIONS_AI_TIMEOUT', 120),
];
