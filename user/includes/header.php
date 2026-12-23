<?php
declare(strict_types=1);

// This file is a component. It must be required by an application page.
if (!defined('SUU_APP') || SUU_APP !== true) {
    http_response_code(404);
    exit;
}

function suu_header_assets(): void
{
    ?>
<link rel="stylesheet" href="/assets/suu/header.css">
<style>
/* Keep the navigation consistent even on pages with their own display rules. */
#site-header[data-page],#dock.dock{--muted:#7b818c}
#site-header .top nav .suu-menu-museum{display:inline-flex;align-items:center;gap:6px}
#site-header[data-page] .top nav a.suu-menu-museum::before{content:none}
#site-header .top nav .suu-menu-museum svg{display:block;flex:none}
#site-header[data-page] .header-ctx .ctx-dot{
  width:6px;height:6px;border-radius:50%;background:var(--accent,#ffaf00);
}
@media(min-width:961px) and (max-width:1180px){
  #site-header[data-page] .top nav{display:flex}
  #site-header[data-page] .top nav a{padding-inline:9px}
}
@media(max-width:960px){
  #site-header[data-page] ~ nav#dock.dock{display:flex}
  .museum-page:has(#hud:not(.hidden)) #joy,
  .museum-page:has(#hud:not(.hidden)) #jump{bottom:calc(76px + env(safe-area-inset-bottom,0px))}
  .museum-page:has(#hud:not(.hidden)) #act{bottom:calc(88px + env(safe-area-inset-bottom,0px))}
  .museum-page:has(#hud:not(.hidden)) #keys{bottom:calc(73px + env(safe-area-inset-bottom,0px))}
}
@media(max-height:540px){
  #site-header[data-page]{top:calc(6px + env(safe-area-inset-top,0px))}
  #site-header[data-page] .top{height:46px}
  #site-header[data-page] .brand svg{height:20px}
  #site-header[data-page] #launch,#site-header[data-page] .user-pill{min-height:32px}
}
</style>
<script src="/assets/suu/header.js" defer></script>
<script src="/assets/suu/session.js" defer></script>
    <?php
}

function suu_render_header(array $user = [], string $page = 'index'): void
{
    $isIndex = $page === 'index';
    $activeSection = $isIndex ? 'featured' : ($page === 'museum' ? 'museum' : '');
    $context = ['index' => 'ผลงานเด่น', 'museum' => 'พิพิธภัณฑ์', 'ai' => 'Mali AI'][$page] ?? 'suu';
    $current = static fn(string $section): string => $activeSection === $section ? ' aria-current="true"' : '';
    $portalPath = $isIndex ? '' : '/user/';
    $loggedIn = !empty($user['id']);
    $name = is_string($user['name'] ?? null) ? trim($user['name']) : '';
    $name = $name !== '' ? $name : 'ผู้ใช้';
    $initial = preg_match('/\X/u', $name, $match) === 1 ? $match[0] : 's';
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $picture = is_string($user['picture'] ?? null) ? trim($user['picture']) : '';
    $localPicture = str_starts_with($picture, '/') && !str_starts_with($picture, '//');
    $httpsPicture = str_starts_with(strtolower($picture), 'https://')
        && filter_var($picture, FILTER_VALIDATE_URL) !== false;
    $credentials = $httpsPicture && (parse_url($picture, PHP_URL_USER) !== null
        || parse_url($picture, PHP_URL_PASS) !== null);
    if ((!$localPicture && !$httpsPicture) || $credentials
        || str_contains($picture, '\\') || preg_match('/[\x00-\x20\x7f]/', $picture) === 1) {
        $picture = '';
    }
    ?>
<svg aria-hidden="true" width="0" height="0" class="suu-header-symbols"><defs>
<symbol id="brand-mali" viewBox="7.27 4.36 65.76 26.97">
<defs />
  <g style="font-weight:800;font-size:34px;font-family:Arial, 'Helvetica Neue', Helvetica, sans-serif;letter-spacing:-1.8px;fill:#222327" aria-label="Mali.">
    <path d="M 27.698242,30 V 15.822266 q 0,-0.481446 0,-0.962891 0.0166,-0.481445 0.166016,-4.133789 -1.178711,4.46582 -1.743164,6.225586 L 21.904297,30 H 18.417969 L 14.201172,16.951172 12.424805,10.725586 q 0.199218,3.851562 0.199218,5.09668 V 30 H 8.2744141 V 6.6083984 h 6.5576169 l 4.183594,13.0820316 0.365234,1.261718 0.796875,3.137696 1.045899,-3.751953 4.299804,-13.7294926 h 6.524415 V 30 Z m 11.348438,0.332031 q -2.606445,0 -4.067382,-1.411133 -1.460938,-1.427734 -1.460938,-4.000976 0,-2.789063 1.80957,-4.25 1.826172,-1.460938 5.279297,-1.494141 l 3.868164,-0.06641 v -0.913086 q 0,-1.759766 -0.614257,-2.606445 -0.614258,-0.863281 -2.008789,-0.863281 -1.294922,0 -1.90918,0.597656 -0.597656,0.581054 -0.74707,1.942383 L 34.331837,17.03418 q 0.448242,-2.623047 2.390625,-3.967774 1.958984,-1.361328 5.329101,-1.361328 3.403321,0 5.246094,1.676758 1.842773,1.676758 1.842773,4.764648 V 24.6875 q 0,1.510742 0.332032,2.091797 0.348633,0.564453 1.145508,0.564453 0.53125,0 1.029296,-0.09961 v 2.523437 q -0.415039,0.09961 -0.74707,0.182617 -0.332031,0.08301 -0.664062,0.132813 -0.332032,0.0498 -0.713868,0.08301 -0.365234,0.0332 -0.863281,0.0332 -1.759765,0 -2.606445,-0.863282 -0.830078,-0.863281 -0.996094,-2.540039 h -0.09961 q -1.958985,3.536133 -5.910157,3.536133 z m 5.428711,-8.649414 -2.390625,0.0332 q -1.626953,0.06641 -2.307617,0.365235 -0.680664,0.282226 -1.045898,0.879882 -0.348633,0.597657 -0.348633,1.59375 0,1.278321 0.581055,1.90918 0.597656,0.614258 1.577148,0.614258 1.095703,0 1.992188,-0.597656 0.913086,-0.597657 1.427734,-1.643555 0.514648,-1.0625 0.514648,-2.241211 z M 52.00547,30 V 5.3632812 h 4.665039 V 30 Z M 59.651756,8.7998047 V 5.3632812 h 4.665039 V 8.7998047 Z M 59.651756,30 V 12.037109 h 4.665039 V 30 Z" />
    <path style="fill:#ed9b24" d="m 67.23164,30 v -5.063477 h 4.797851 V 30 Z" />
  </g>
</symbol>
<symbol id="brand-museum" viewBox="8.58 16.76 162.95 26.68">
<defs />
  <path d="m 31.181152,35.056641 q 0,3.449707 -2.834472,5.427246 -2.8125,1.955566 -7.800293,1.955566 -4.899903,0 -7.514649,-1.538086 -2.592773,-1.560058 -3.4497067,-4.833984 l 5.4272457,-0.812988 q 0.461426,1.691894 1.582032,2.395019 1.142578,0.703125 3.955078,0.703125 2.592773,0 3.779297,-0.65918 1.186523,-0.659179 1.186523,-2.065429 0,-1.142578 -0.966797,-1.801758 -0.944824,-0.681152 -3.22998,-1.142578 -5.229493,-1.032715 -7.053223,-1.911621 -1.82373,-0.900879 -2.790527,-2.307129 -0.944825,-1.428223 -0.944825,-3.493653 0,-3.405761 2.614747,-5.29541 2.636718,-1.911621 7.44873,-1.911621 4.240723,0 6.811523,1.647949 2.592774,1.64795 3.229981,4.768067 l -5.471191,0.571289 q -0.263672,-1.450195 -1.296387,-2.15332 -1.032715,-0.725098 -3.273926,-0.725098 -2.197266,0 -3.295898,0.571289 -1.098633,0.549316 -1.098633,1.867676 0,1.032715 0.834961,1.647949 0.856933,0.593262 2.856445,0.988769 2.790527,0.57129 4.943848,1.186524 2.175293,0.593262 3.471679,1.428223 1.31836,0.83496 2.087403,2.15332 0.791015,1.296387 0.791015,3.339844 z m 7.810547,-16.831055 v 13.337402 q 0,6.262207 4.21875,6.262207 2.241211,0 3.603516,-1.911621 1.384277,-1.933594 1.384277,-4.943847 V 18.225586 h 6.174317 v 18.457031 q 0,3.032227 0.175781,5.317383 h -5.888672 q -0.263672,-3.164063 -0.263672,-4.724121 h -0.109863 q -1.230469,2.702637 -3.14209,3.933105 -1.889648,1.230469 -4.504395,1.230469 -3.779296,0 -5.800781,-2.307129 -2.021484,-2.329101 -2.021484,-6.811523 V 18.225586 Z m 24.487793,0 v 13.337402 q 0,6.262207 4.21875,6.262207 2.241211,0 3.603516,-1.911621 1.384277,-1.933594 1.384277,-4.943847 V 18.225586 h 6.174317 v 18.457031 q 0,3.032227 0.175781,5.317383 h -5.888672 q -0.263672,-3.164063 -0.263672,-4.724121 h -0.109863 q -1.230469,2.702637 -3.14209,3.933105 -1.889649,1.230469 -4.504395,1.230469 -3.779296,0 -5.800781,-2.307129 -2.021484,-2.329101 -2.021484,-6.811523 V 18.225586 Z" style="font-weight:900;font-size:45px;font-family:Arial, 'Helvetica Neue', Helvetica, sans-serif;letter-spacing:-3px;fill:#20201f" aria-label="suu" />
  <circle cx="88" cy="37" r="5" fill="#ffb300" />
  <path d="m 110.6582,42 v -5.003906 q 0,-0.169922 0,-0.339844 0.006,-0.169922 0.0586,-1.458984 -0.41602,1.576171 -0.61524,2.197265 L 108.61328,42 h -1.23047 l -1.48828,-4.605469 -0.62695,-2.197265 q 0.0703,1.359375 0.0703,1.798828 V 42 h -1.53516 v -8.255859 h 2.31446 l 1.47656,4.617187 0.12891,0.445313 0.28125,1.107421 0.36914,-1.324218 1.51758,-4.845703 h 2.30273 V 42 Z m 9.57422,0.117187 q -1.70508,0 -2.61328,-0.832031 -0.90234,-0.832031 -0.90234,-2.378906 v -5.162109 h 1.72851 v 5.027343 q 0,0.978516 0.46289,1.488282 0.46875,0.503906 1.3711,0.503906 0.92578,0 1.42383,-0.527344 0.49804,-0.533203 0.49804,-1.523437 v -4.96875 h 1.72852 v 5.074218 q 0,1.570313 -0.97266,2.4375 -0.9668,0.861328 -2.72461,0.861328 z m 14.96485,-2.496093 q 0,1.21289 -0.90235,1.857422 -0.89648,0.638671 -2.63672,0.638671 -1.58789,0 -2.49023,-0.5625 -0.90235,-0.5625 -1.16016,-1.705078 l 1.66992,-0.27539 q 0.16993,0.65625 0.66211,0.955078 0.49219,0.292969 1.36524,0.292969 1.81054,0 1.81054,-1.101563 0,-0.351562 -0.21093,-0.580078 -0.20508,-0.228516 -0.58594,-0.380859 -0.375,-0.152344 -1.44727,-0.369141 -0.92578,-0.216797 -1.28906,-0.345703 -0.36328,-0.134766 -0.65625,-0.310547 -0.29297,-0.181641 -0.49805,-0.433594 -0.20507,-0.251953 -0.32226,-0.591797 -0.11133,-0.339843 -0.11133,-0.779297 0,-1.11914 0.83789,-1.710937 0.84375,-0.597656 2.44922,-0.597656 1.53516,0 2.30273,0.480468 0.77344,0.480469 0.9961,1.587891 l -1.67578,0.228516 q -0.12891,-0.533203 -0.52735,-0.802735 -0.39257,-0.269531 -1.13086,-0.269531 -1.57031,0 -1.57031,0.984375 0,0.322266 0.16406,0.527344 0.16993,0.205078 0.49805,0.351562 0.32813,0.140625 1.33008,0.357422 1.18945,0.251953 1.69922,0.46875 0.51562,0.210938 0.81445,0.498047 0.29883,0.28125 0.45703,0.679688 0.15821,0.392578 0.15821,0.908203 z M 139.46875,42 v -8.255859 h 6.49219 v 1.335937 h -4.76367 v 2.074219 h 4.40625 v 1.335937 h -4.40625 v 2.173828 h 5.0039 V 42 Z m 14.4375,0.117187 q -1.70508,0 -2.61328,-0.832031 -0.90235,-0.832031 -0.90235,-2.378906 v -5.162109 h 1.72852 v 5.027343 q 0,0.978516 0.46289,1.488282 0.46875,0.503906 1.37109,0.503906 0.92579,0 1.42383,-0.527344 0.49805,-0.533203 0.49805,-1.523437 v -4.96875 h 1.72852 v 5.074218 q 0,1.570313 -0.97266,2.4375 -0.9668,0.861328 -2.72461,0.861328 z M 168.99414,42 v -5.003906 q 0,-0.169922 0,-0.339844 0.006,-0.169922 0.0586,-1.458984 -0.41601,1.576171 -0.61523,2.197265 L 166.94922,42 h -1.23047 l -1.48828,-4.605469 -0.62695,-2.197265 q 0.0703,1.359375 0.0703,1.798828 V 42 h -1.53516 v -8.255859 h 2.31445 l 1.47657,4.617187 0.1289,0.445313 0.28125,1.107421 0.36914,-1.324218 1.51758,-4.845703 h 2.30274 V 42 Z" style="font-weight:600;font-size:12px;font-family:Arial, 'Helvetica Neue', Helvetica, sans-serif;letter-spacing:3px;fill:#20201f" aria-label="MUSEUM" />
</symbol>
<symbol id="brand-mali-flower" viewBox="-32 -32 64 64">
<g fill="#26282b">
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(0)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(36)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(72)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(108)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(144)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(180)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(216)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(252)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(288)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(324)" />
  </g>
  <circle cx="0" cy="0" r="6.6" fill="#f3a327" />
</symbol>
<symbol id="brand-museum-icon" viewBox="0 0 64 64">
<g transform="rotate(-9 30 34)" stroke="#20201f" stroke-linecap="round" stroke-linejoin="round">
    <path d="M20 49v6m21-6v6" fill="none" stroke-width="4.6"/>
    <path d="M11 33 6.5 30m43 7 5-4" fill="none" stroke-width="3.6"/>
    <rect x="10" y="15" width="43" height="37" rx="10" fill="#ffbf32" stroke-width="3.3"/>
    <rect x="16.5" y="21.5" width="30" height="24" rx="6" fill="#fff9e9" stroke-width="2.2"/>
    <ellipse cx="24.5" cy="31.5" rx="1.9" ry="2.3" fill="#20201f" stroke="none"/>
    <path d="M34.5 32q2.3-3.4 4.6-.6m-11.4 6.2q3 3.5 6.5-.5" fill="none" stroke-width="1.9"/>
  </g>
  <path d="M51 5.5c.7 5 2.4 6.7 7.4 7.4-5 .7-6.7 2.4-7.4 7.4-.7-5-2.4-6.7-7.4-7.4 5-.7 6.7-2.4 7.4-7.4Z"
    fill="#ffaf00" stroke="#20201f" stroke-width="2.5" stroke-linejoin="round"/>
</symbol>
</defs></svg>
<div class="scroll-rail" aria-hidden="true"><div class="scroll-bar" id="scroll-bar"></div></div>

<header id="site-header" data-page="<?= $isIndex ? 'index' : 'other' ?>">
  <div class="shell top">
    <div class="header-brands">
    <a class="brand" href="<?= $portalPath ?>#top" aria-label="suu หน้าแรก">
      <svg class="logo" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1220 604" role="img" aria-label="suu">
  <path id="open-shackle" fill="#FFAF00" d="M 629.19 309.25 C 629.30 308.84 628.86 304.68 628.22 300.00 C 622.26 256.40 620.34 191.00 624.36 168.50 C 637.40 95.48 685.66 40.96 756.14 19.62 C 772.99 14.52 787.32 12.55 807.00 12.60 C 825.98 12.66 834.53 13.78 852.05 18.49 C 882.51 26.68 904.81 39.72 928.09 62.94 C 952.53 87.33 967.46 114.22 976.41 149.98 C 981.66 170.97 982.49 179.24 982.50 210.50 L 982.50 238.50 L 979.81 244.00 C 975.33 253.15 969.87 257.85 960.57 260.53 C 945.55 264.87 930.09 258.29 924.08 245.00 C 922.24 240.94 922.04 238.45 922.02 219.36 C 921.99 187.23 920.09 173.07 912.84 151.00 C 899.93 111.69 869.61 83.96 829.50 74.78 C 818.99 72.37 796.69 71.92 786.00 73.89 C 733.81 83.53 695.30 122.05 686.34 173.54 C 684.10 186.40 684.16 220.98 686.47 250.50 C 687.37 262.05 688.37 275.66 688.69 280.75 C 689.01 285.84 689.66 290.00 690.14 290.00 C 690.61 290.00 691.00 290.45 691.00 291.00 C 691.00 291.62 685.88 292.00 677.64 292.00 C 655.51 292.00 645.89 294.86 636.77 304.16 C 631.67 309.37 628.64 311.40 629.19 309.25 Z" />
  <path id="letter-s" fill="#20201F" d="M 174.50 583.37 C 116.67 577.47 65.30 555.59 32.96 523.09 C 21.44 511.51 16.65 503.66 13.42 491.01 C 10.78 480.70 11.81 465.77 15.88 455.37 C 23.20 436.62 38.34 421.87 55.90 416.38 C 58.43 415.58 64.33 414.67 69.00 414.34 C 83.87 413.30 93.33 416.86 110.54 429.98 C 129.39 444.36 146.95 452.87 169.38 458.52 C 192.05 464.23 208.41 465.04 226.49 461.35 C 253.29 455.88 264.34 435.71 249.54 419.25 C 240.44 409.13 227.75 404.71 180.00 395.02 C 132.83 385.45 111.59 379.13 87.50 367.50 C 51.49 350.10 29.39 325.43 19.43 291.50 C 16.19 280.49 15.10 261.69 16.94 248.85 C 18.32 239.19 23.49 222.95 28.07 213.83 C 49.83 170.56 92.60 141.41 148.00 132.09 C 206.30 122.29 279.22 131.72 329.81 155.58 C 339.29 160.05 342.24 162.03 347.93 167.72 C 369.67 189.46 369.09 220.76 346.52 243.46 C 338.38 251.65 330.45 256.20 319.40 259.02 C 304.69 262.79 297.02 261.44 275.50 251.35 C 242.69 235.95 221.91 229.86 197.23 228.40 C 178.92 227.32 159.88 232.08 151.62 239.81 C 143.29 247.61 142.92 260.99 150.80 269.36 C 158.72 277.76 172.85 282.63 209.20 289.45 C 282.78 303.27 298.69 307.53 322.41 319.77 C 364.64 341.56 387.63 382.88 385.71 433.50 C 383.81 483.63 360.11 524.62 316.73 552.81 C 295.04 566.91 268.84 576.28 236.32 581.58 C 226.87 583.12 184.14 584.36 174.50 583.37 Z" />
  <path id="letter-u-first" fill="#20201F" d="M 568.59 588.96 C 515.09 584.49 470.76 564.53 437.69 530.01 C 413.02 504.27 397.76 471.92 392.91 435.05 C 392.30 430.45 391.90 385.25 391.89 319.50 C 391.86 211.53 391.87 211.50 394.03 204.50 C 399.82 185.80 412.73 170.25 429.54 161.73 C 440.99 155.94 457.17 153.27 470.32 155.01 C 494.46 158.20 511.45 170.49 520.21 191.11 L 522.50 196.50 L 523.03 310.00 C 523.62 435.71 523.18 427.56 530.21 442.00 C 537.95 457.91 554.16 466.93 575.09 466.98 C 582.39 467.00 594.76 464.19 600.67 461.16 C 610.77 455.99 619.07 444.23 623.26 429.14 C 625.27 421.92 625.42 418.53 625.94 368.00 C 626.46 318.22 626.63 314.26 628.37 311.00 C 632.22 303.82 636.95 299.16 643.95 295.66 C 653.93 290.67 661.16 289.76 687.21 290.25 C 712.60 290.72 715.84 291.34 731.00 298.67 C 743.40 304.67 752.78 313.81 758.75 325.73 C 765.05 338.33 765.22 340.54 764.71 403.19 C 764.23 461.88 764.07 464.07 758.88 483.00 C 753.78 501.58 742.44 522.82 730.32 536.48 C 709.65 559.78 676.56 578.20 643.25 584.93 C 637.89 586.02 629.67 587.39 625.00 587.98 C 613.07 589.50 581.58 590.04 568.59 588.96 Z" />
  <path id="letter-u-second" fill="#20201F" d="M 951.50 590.87 C 917.35 588.24 886.88 580.45 861.96 567.97 C 821.04 547.48 795.56 514.95 785.76 470.69 C 783.55 460.71 783.50 459.19 783.50 398.00 C 783.50 336.63 783.54 335.40 785.63 329.87 C 792.09 312.81 807.13 299.54 827.50 292.92 C 833.74 290.90 836.99 290.61 857.53 290.24 C 875.10 289.92 882.64 290.18 889.31 291.33 C 905.94 294.20 917.27 301.72 923.25 313.85 L 926.50 320.45 L 927.08 369.98 C 927.59 413.04 927.89 420.28 929.42 425.50 C 936.33 449.19 952.09 463.49 977.50 469.12 C 986.90 471.20 1008.82 470.71 1018.14 468.20 C 1030.40 464.89 1039.51 459.75 1047.50 451.62 C 1055.55 443.43 1059.72 436.17 1063.67 423.47 L 1066.46 414.50 L 1067.01 313.00 C 1067.51 218.01 1067.67 211.15 1069.39 206.00 C 1079.84 174.69 1107.78 154.90 1141.50 154.90 C 1168.29 154.90 1189.58 167.05 1200.66 188.68 C 1208.46 203.91 1208.13 197.69 1207.72 322.00 C 1207.32 442.22 1207.66 434.73 1201.56 458.17 C 1185.37 520.46 1133.49 567.21 1062.00 583.95 C 1031.89 591.00 988.47 593.72 951.50 590.87 Z" />
</svg>
    </a>
      <span class="header-brand-divider" aria-hidden="true"></span>
      <a href="/user/ai" id="launch" data-mali-launch <?= $isIndex ? 'aria-haspopup="dialog"' : '' ?> aria-label="เปิด Mali AI"><svg class="mali-flower" viewBox="0 0 64 64" aria-hidden="true" focusable="false"><use href="#brand-mali-flower"/></svg><svg class="mali-wordmark" viewBox="0 0 65.76 26.97" aria-hidden="true" focusable="false"><use href="#brand-mali"/></svg></a>
    </div>

    <!-- Mobile & tablet center dynamic section indicator -->
    <div class="header-ctx" id="header-ctx" aria-live="polite">
      <span class="ctx-dot" aria-hidden="true"></span>
      <span id="header-ctx-text"><?= $escape($context) ?></span>
    </div>

    <div class="top-right">
      <nav aria-label="เมนูหลัก">
        <a href="<?= $portalPath ?>#featured" data-section="featured"<?= $current('featured') ?><?= $isIndex ? ' class="is-active"' : '' ?>>ผลงานเด่น</a>
        <a href="<?= $portalPath ?>#top10" data-section="top10"<?= $current('top10') ?>>10 อันดับสูงสุด</a>
        <a href="<?= $portalPath ?>#library" data-section="library"<?= $current('library') ?>>คลังผลงานทั้งหมด</a>
        <a class="suu-menu-museum" href="/user/museum"<?= $current('museum') ?>><svg viewBox="0 0 64 64" width="18" height="18" aria-hidden="true" focusable="false"><use href="#brand-museum-icon" stroke="none"/></svg><span>พิพิธภัณฑ์</span></a>
      </nav>
      <?php if ($isIndex): ?>
<button type="button" class="hdr-search-btn" id="hdr-search-btn" aria-label="ค้นหาผลงาน">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7.5"/><path d="m20.5 20.5-4-4"/></svg>
      </button>
<?php else: ?>
<a href="/user/?header=search#library" class="hdr-search-btn" id="hdr-search-btn" aria-label="ค้นหาผลงาน">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7.5"/><path d="m20.5 20.5-4-4"/></svg>
      </a>
<?php endif; ?>
      <?php if ($isIndex): ?>
<button id="add" class="btn-primary" type="button">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
        <span>เพิ่มเกียรติบัตร</span>
      </button>
<?php else: ?>
<a href="/user/?header=add" id="add" class="btn-primary" >
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
        <span>เพิ่มเกียรติบัตร</span>
      </a>
<?php endif; ?>
      <?php if ($loggedIn): ?>
        <a href="/user/recovery" class="user-pill suu-recover" aria-label="ย้ายบัญชี" title="ย้ายบัญชี"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 8h16l-4-4M20 16H4l4 4"/></svg><span>ย้ายบัญชี</span></a>
        <form method="post" action="/user/login" style="display:contents"><input type="hidden" name="csrf_token" value="<?= $escape(suu_csrf_token()) ?>"><button name="logout" value="1" type="submit" class="user-pill" aria-label="ออกจากระบบ" title="ออกจากระบบ (<?= $escape($name) ?>)">
          <?php if ($picture !== ''): ?>
            <img src="<?= $escape($picture) ?>" alt="" referrerpolicy="no-referrer">
          <?php else: ?>
            <span class="user-fallback" aria-hidden="true"><?= $escape($initial) ?></span>
          <?php endif; ?>
          <span>ออกจากระบบ</span>
        </button></form>
      <?php else: ?>
        <a href="/user/login" class="user-pill sign-in">เข้าสู่ระบบ</a>
      <?php endif; ?>
    </div>
  </div>
</header>

<nav class="dock" id="dock" aria-label="เมนูหลัก">
  <a href="<?= $portalPath ?>#featured" data-section="featured"<?= $current('featured') ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 3 8l9 5 9-5-9-5Z"/><path d="m3 13 9 5 9-5"/></svg><span class="lbl">เด่น</span></a>
  <a href="<?= $portalPath ?>#top10" data-section="top10"<?= $current('top10') ?>><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 21V10M12 21V4M19 21v-7"/></svg><span class="lbl">อันดับ</span></a>
  <a href="<?= $portalPath ?>#library" data-section="library"<?= $current('library') ?>><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="4" width="7" height="7" rx="2"/><rect x="13" y="4" width="7" height="7" rx="2"/><rect x="4" y="13" width="7" height="7" rx="2"/><rect x="13" y="13" width="7" height="7" rx="2"/></svg><span class="lbl">คลัง</span></a>
  <a href="/user/museum"<?= $current('museum') ?> aria-label="พิพิธภัณฑ์"><svg viewBox="0 0 64 64" width="18" height="18" aria-hidden="true" focusable="false"><use href="#brand-museum-icon" stroke="none"/></svg><span class="lbl">พิพิธภัณฑ์</span></a>
  <a href="/user/ai" data-mali-launch id="dock-ai" aria-label="เปิดหน้า AI"><svg class="mali-flower" viewBox="0 0 64 64" aria-hidden="true" focusable="false"><use href="#brand-mali-flower"/></svg></a>
  <?php if ($isIndex): ?>
<button type="button" id="dock-add" class="dock-add" aria-label="เพิ่มเกียรติบัตร"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
<?php else: ?>
<a href="/user/?header=add" id="dock-add" class="dock-add" aria-label="เพิ่มเกียรติบัตร"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></a>
<?php endif; ?>
</nav>

<?php
}
