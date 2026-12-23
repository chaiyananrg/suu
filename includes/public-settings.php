<?php
declare(strict_types=1);
if (!defined('SUU_PUBLIC')) {http_response_code(404);exit;}
/* Public-only configuration. Do not put DB credentials or API keys here. */
const SUU_PUBLIC_ORIGIN='https://suu.ct.ws';
const SUU_PUBLIC_NAME='suu';
const SUU_PUBLIC_FULL_NAME='Student Unlock to University';
const SUU_PUBLIC_DEVELOPER='นายชัยนันท์ ฤทธิสิงห์';
const SUU_PUBLIC_EMAIL='chaiyanan.rg@gmail.com';
const SUU_PUBLIC_UPDATED='2026-12-22';
// Optional: paste only the token from your own Google Search Console HTML tag.
// Leave blank if you verify using Google's HTML file upload.
const SUU_GOOGLE_SITE_VERIFICATION='';
function suu_pages(): array {
    return [
        'home'=>['path'=>'/','label'=>'หน้าแรก','title'=>'suu | เก็บเกียรติบัตรและจัดพอร์ตโฟลิโอสำหรับนักเรียน','description'=>'suu (Student Unlock to University) ระบบเก็บเกียรติบัตร จัดคลังผลงาน เตรียม Portfolio ด้วย Mali AI และพิพิธภัณฑ์ผลงาน 3D สำหรับนักเรียน'],
        'about'=>['path'=>'/about/','label'=>'เกี่ยวกับ suu','title'=>'เกี่ยวกับ suu | Student Unlock to University','description'=>'รู้จัก suu แพลตฟอร์มจัดเก็บเกียรติบัตรและคลังผลงานสำหรับนักเรียน แนวคิด ผู้พัฒนา และเป้าหมายในการเตรียมพอร์ตโฟลิโอ'],
        'portfolio'=>['path'=>'/portfolio/','label'=>'คลังเกียรติบัตร','title'=>'ระบบเก็บเกียรติบัตรออนไลน์และจัด Portfolio | suu','description'=>'จัดเก็บรูปเกียรติบัตร แบ่งหมวดหมู่ ค้นหาและคัดเลือกผลงานสำคัญ เพื่อเตรียมข้อมูล Portfolio สำหรับสมัครเรียนต่อ'],
        'mali'=>['path'=>'/mali-ai/','label'=>'Mali AI','title'=>'Mali AI | อ่านเกียรติบัตร OCR และช่วยจัดข้อมูล | suu','description'=>'รู้จัก Mali AI ผู้ช่วยอ่านภาพเกียรติบัตรภาษาไทยและอังกฤษ สรุปข้อความเพื่อช่วยกรอกข้อมูลผลงาน พร้อมแนวทางตรวจสอบผล AI'],
        'museum'=>['path'=>'/museum-guide/','label'=>'พิพิธภัณฑ์ 3D','title'=>'suu Museum | พิพิธภัณฑ์เกียรติบัตรและผลงาน 3D','description'=>'สำรวจแนวคิดพิพิธภัณฑ์ผลงาน 3 มิติของ suu เปลี่ยนคลังเกียรติบัตรให้เป็นพื้นที่แสดงความสำเร็จในโลกเสมือน'],
        'guide'=>['path'=>'/guide/','label'=>'คู่มือใช้งาน','title'=>'คู่มือเก็บเกียรติบัตรและเตรียมพอร์ตโฟลิโอ | suu','description'=>'คู่มือเริ่มเก็บเกียรติบัตรออนไลน์ จัดหมวดหมู่ ตรวจข้อมูลจาก OCR คัดเลือกผลงาน และเตรียมพอร์ตโฟลิโอสมัครเรียนต่อ'],
        'faq'=>['path'=>'/faq/','label'=>'คำถามที่พบบ่อย','title'=>'คำถามที่พบบ่อย | suu — บัญชี เกียรติบัตร และ Mali AI','description'=>'คำตอบเกี่ยวกับการเข้าสู่ระบบ Google การเพิ่มเกียรติบัตร ความเป็นส่วนตัว ผล OCR การย้ายบัญชี และการเข้าถึง Museum'],
        'security'=>['path'=>'/security/','label'=>'ความปลอดภัย','title'=>'ความปลอดภัยและการดูแลบัญชี | suu','description'=>'แนวทางรักษาความปลอดภัยของบัญชี Google คลังเกียรติบัตร การออกจากระบบ และการขอความช่วยเหลือเมื่อเข้าถึงบัญชีเดิมไม่ได้'],
        'privacy'=>['path'=>'/privacy/','label'=>'นโยบายความเป็นส่วนตัว','title'=>'นโยบายความเป็นส่วนตัว | suu','description'=>'อ่านรายละเอียดการเก็บ ใช้ เปิดเผย และดูแลข้อมูลส่วนบุคคลของ suu รวมถึง Google Login, เกียรติบัตร, Mali AI และสิทธิของผู้ใช้งาน'],
        'terms'=>['path'=>'/terms/','label'=>'เงื่อนไขการใช้งาน','title'=>'เงื่อนไขการใช้งาน | suu','description'=>'เงื่อนไขสำหรับผู้ใช้ระบบเก็บเกียรติบัตรออนไลน์ suu ข้อกำหนดเกี่ยวกับบัญชี เนื้อหา สิทธิ และข้อจำกัดของบริการ AI'],
        'cookies'=>['path'=>'/cookies/','label'=>'นโยบายคุกกี้','title'=>'นโยบายคุกกี้และการจัดเก็บข้อมูลในเบราว์เซอร์ | suu','description'=>'ข้อมูลเกี่ยวกับคุกกี้สำหรับเข้าสู่ระบบ การจำอุปกรณ์ การตั้งค่า Museum และวิธีควบคุมคุกกี้ของ suu'],
        'contact'=>['path'=>'/contact/','label'=>'ติดต่อเรา','title'=>'ติดต่อ suu | ผู้พัฒนาและการช่วยเหลือผู้ใช้งาน','description'=>'ติดต่อผู้พัฒนา suu สำหรับคำถามเกี่ยวกับการจัดเก็บเกียรติบัตร การแจ้งปัญหา การย้ายบัญชี และการใช้สิทธิข้อมูลส่วนบุคคล'],
    ];
}
