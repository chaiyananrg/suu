<?php
declare(strict_types=1);
define('SUU_PUBLIC',true);
require __DIR__.'/includes/public-settings.php';
header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
foreach(suu_pages() as $key=>$page) {
 echo '  <url><loc>'.htmlspecialchars(SUU_PUBLIC_ORIGIN.$page['path'],ENT_XML1|ENT_QUOTES,'UTF-8').'</loc>';
 // Use only a known content revision date. Never substitute today's date on every request.
 echo '<lastmod>'.htmlspecialchars($page['lastmod']??SUU_PUBLIC_UPDATED,ENT_XML1|ENT_QUOTES,'UTF-8').'</lastmod></url>'."\n";
}
foreach(['home','about','portfolio','mali','museum','guide','faq','security','contact'] as $key){
 $page=suu_pages()[$key];echo '<url><loc>'.htmlspecialchars(SUU_PUBLIC_ORIGIN.'/en'.$page['path'],ENT_XML1|ENT_QUOTES,'UTF-8').'</loc><lastmod>2026-12-22</lastmod></url>'."\n";
}
echo "</urlset>\n";
