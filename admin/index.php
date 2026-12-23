<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';$a=require_admin($db);
$period=($_GET['period']??'30')==='90'?90:30;
$start=date('Y-m-d',strtotime('-'.($period-1).' days'));
$today=date('Y-m-d');$month=date('Y-m-01');
$stats=[
 ['บัญชีทั้งหมด',count_value($db,'SELECT COUNT(*) FROM users'),'รวมบัญชีที่ถูกย้ายหรือระงับ'],
 ['บัญชีที่ยังใช้งานได้',count_value($db,'SELECT COUNT(*) FROM users u LEFT JOIN suu_user_control c ON c.user_id=u.id WHERE COALESCE(c.disabled,0)=0'),'ไม่รวมบัญชีที่ถูกปิด'],
 ['เกียรติบัตรทั้งหมด',count_value($db,'SELECT COUNT(*) FROM certificates'),'จำนวนปัจจุบันในระบบ'],
 ['ผู้ใช้วันนี้',count_value($db,'SELECT COUNT(*) FROM suu_activity WHERE day=?',[$today]),'บัญชีไม่ซ้ำ'],
 ['ผู้ใช้เดือนนี้',count_value($db,'SELECT COUNT(DISTINCT user_id) FROM suu_activity WHERE day>=? AND day<=?',[$month,$today]),'บัญชีไม่ซ้ำ'],
 ['บัญชีใหม่วันนี้',count_value($db,"SELECT COUNT(*) FROM suu_events WHERE event_type='account_created' AND occurred_at>=?",[$today]),'หลังติดตั้งระบบสถิติ'],
 ['บัญชีใหม่เดือนนี้',count_value($db,"SELECT COUNT(*) FROM suu_events WHERE event_type='account_created' AND occurred_at>=?",[$month]),'หลังติดตั้งระบบสถิติ'],
 ['เกียรติบัตรเพิ่มวันนี้',count_value($db,"SELECT COUNT(*) FROM suu_events WHERE event_type='certificate_added' AND occurred_at>=?",[$today]),'จำนวนที่เพิ่มสำเร็จ'],
 ['เกียรติบัตรเพิ่มเดือนนี้',count_value($db,"SELECT COUNT(*) FROM suu_events WHERE event_type='certificate_added' AND occurred_at>=?",[$month]),'จำนวนที่เพิ่มสำเร็จ']
];
function series(PDO $db,string $sql,array $args,string $start,int $days):array{
 $raw=q($db,$sql,$args)->fetchAll(PDO::FETCH_KEY_PAIR);$data=[];for($i=0;$i<$days;$i++){ $d=date('Y-m-d',strtotime("+$i days",strtotime($start)));$data[$d]=(int)($raw[$d]??0);}return $data;
}
$activity=series($db,'SELECT day,COUNT(*) FROM suu_activity WHERE day>=? GROUP BY day',[$start],$start,$period);
$added=series($db,"SELECT DATE(occurred_at),COUNT(*) FROM suu_events WHERE event_type='certificate_added' AND occurred_at>=? GROUP BY DATE(occurred_at)",[$start],$start,$period);
$new=series($db,"SELECT DATE(occurred_at),COUNT(*) FROM suu_events WHERE event_type='account_created' AND occurred_at>=? GROUP BY DATE(occurred_at)",[$start],$start,$period);
function chart(string $title,array $data,string $theme='amber',bool $wide=false):void{
 $peak=max($data);$max=max(1,$peak);$days=count($data);
 ?><section class="panel chart-panel <?=h($theme)?> <?=$wide?'chart-wide':''?>">
 <div class="chart-heading"><div><h2><?=h($title)?></h2><p class="muted">สูงสุด <?=number_format($peak)?> ต่อวัน</p></div><span class="chart-mark"><?php admin_icon($theme==='amber'?'activity':($theme==='ink'?'certificate':'plus'))?></span></div>
 <div class="chart-scroll <?=$days>30?'long-range':''?>" tabindex="0" aria-label="กราฟรายวัน เลื่อนดูช่วงเวลาได้">
   <div class="chart-content">
    <div class="chart-scale" aria-hidden="true"><span><?=number_format($max)?></span><span><?=number_format($max/2,$max%2?1:0)?></span><span>0</span></div>
    <div class="plot"><div class="chart" role="img" aria-label="<?=h($title)?> สูงสุด <?=number_format($peak)?> ต่อวัน">
    <?php foreach($data as $day=>$n):?><div title="<?=h($day)?>: <?=h($n)?>"><span class="bar pct-<?= (int)round($n*100/$max) ?>"></span></div><?php endforeach?>
    </div><div class="axis"><span><?=h(date('d/m',strtotime(array_key_first($data))))?></span><span><?=h(date('d/m',strtotime(array_key_last($data))))?></span></div></div>
   </div>
 </div>
 <?php if($peak===0):?><p class="chart-empty muted">ยังไม่มีข้อมูลที่บันทึกในช่วงนี้</p><?php endif?>
 <details><summary>ดูตัวเลขรายวัน</summary><div class="table-wrap"><table><thead><tr><th>วันที่</th><th>จำนวน</th></tr></thead><tbody><?php foreach(array_reverse($data,true) as $day=>$n):?><tr><td><?=h($day)?></td><td><?=number_format($n)?></td></tr><?php endforeach?></tbody></table></div></details>
 </section><?php
}
admin_head('ภาพรวม','index.php',$a);
$pending=count_value($db,"SELECT COUNT(*) FROM suu_transfer_requests WHERE status='pending'");
?>
<div class="page-intro dashboard-intro"><div><h1>ภาพรวมระบบ</h1><p class="muted">อัปเดต <?=h(date('d/m/Y H:i'))?> น. · เวลาไทย</p></div>
<a class="button task-button" href="/admin/transfers"><?php admin_icon('transfer')?><span>คำขอรอตรวจสอบ</span><strong><?=number_format($pending)?></strong><?php admin_icon('arrow')?></a></div>
<section class="overview-grid" aria-label="สถิติทั้งหมด">
<?php foreach(array_slice($stats,0,3) as $i=>[$label,$v,$hint]):?>
<article class="metric metric-<?=$i?>"><div class="metric-top"><span><?=h($label)?></span><span class="metric-icon"><?php admin_icon(['users','security','certificate'][$i])?></span></div><div class="stat"><?=number_format($v)?></div><small><?=h($hint)?></small></article>
<?php endforeach?>
</section>
<section class="today-grid" aria-label="สถิติวันนี้และเดือนนี้">
<?php foreach([['ผู้เข้าใช้งาน','activity',3,4],['บัญชีใหม่','plus',5,6],['เกียรติบัตรที่เพิ่ม','certificate',7,8]] as [$label,$icon,$d,$m]):?>
<article class="daily-card"><div class="daily-title"><span class="small-icon"><?php admin_icon($icon)?></span><h2><?=h($label)?></h2></div><div class="daily-values"><div><small>วันนี้</small><strong><?=number_format($stats[$d][1])?></strong></div><div><small>เดือนนี้</small><strong><?=number_format($stats[$m][1])?></strong></div></div></article>
<?php endforeach?>
</section>
<div class="section-heading"><div><h2>แนวโน้มการใช้งาน</h2><p class="muted">ข้อมูลตั้งแต่เริ่มติดตั้งระบบสถิติ</p></div><div class="segmented" aria-label="ช่วงเวลา"><a href="?period=30" <?=$period===30?'aria-current="true"':''?>>30 วัน</a><a href="?period=90" <?=$period===90?'aria-current="true"':''?>>90 วัน</a></div></div>
<div class="chart-grid"><?php chart('บัญชีที่เข้าใช้งานรายวัน',$activity,'amber',true);chart('เกียรติบัตรที่เพิ่มรายวัน',$added,'ink');chart('บัญชี Google ใหม่รายวัน',$new,'gold');?></div>
<p class="chart-note muted">ช่วงก่อนเริ่มเก็บสถิติที่ไม่มีบันทึก ไม่ได้หมายความว่าไม่มีผู้ใช้งาน</p>
<?php admin_foot();?>
