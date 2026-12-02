# Medic Shift Log — วิธีติดตั้ง (PHP Edition)

เวอร์ชันนี้ย้าย Backend เป็น PHP 8.4 + FrankenPHP บน Vercel Container โดยคงหน้าจอ HTML/CSS/JavaScript เดิมไว้

1. ตั้งค่า Environment Variables ใน Vercel Preview ตาม `README-PHP.md`
2. ตั้ง `DATABASE_URL` เป็น Neon branch สำหรับทดสอบ ไม่ใช้ฐานข้อมูล Production ในการทดสอบเขียนข้อมูล
3. ตรวจว่า Vercel สร้าง Preview จาก branch `php-migration` ด้วย Container runtime
4. ทดสอบ `/health` และ `/api/health` ก่อนทดสอบ Login, เวร, เงินกองกลาง, สต็อก และ Discord
5. ยังไม่ต้องแก้ Production Environment Variables และห้ามรัน `schema.sql` ซ้ำบนฐานข้อมูล Production
