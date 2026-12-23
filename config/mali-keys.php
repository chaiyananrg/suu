<?php
declare(strict_types=1);
defined('SUU_APP') || exit;
// Configure these server-side environment variables; never embed credentials in JavaScript.
define('MALI_OPENROUTER_KEY', trim((string)(getenv('OPENROUTER_API_KEY') ?: '')));
define('MALI_TYPHOON_KEY', trim((string)(getenv('TYPHOON_API_KEY') ?: '')));
define('MALI_NVIDIA_API_KEY', trim((string)(getenv('NVIDIA_API_KEY') ?: '')));
