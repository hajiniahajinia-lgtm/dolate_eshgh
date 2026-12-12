# آزمون مستقل ثبت‌نام و ورود سایت

این ابزار با کتابخانه‌های استاندارد Python، فرم‌های موجود register.php و login.php را از طریق HTTP آزمایش می‌کند؛ مرورگر، SQL یا دسترسی مستقیم به پایگاه داده لازم ندارد.

## هشدار مهم

- اجرای آزمون ثبت‌نام، یک ردیف دائمی در جدول کاربران می‌سازد.
- ابزار هیچ حساب یا داده‌ای را حذف نمی‌کند.
- فقط در محیط آزمایشی و با اجازهٔ مالک سایت اجرا شود.
- برای جلوگیری از اجرای ناخواسته، --base-url اجباری است.
- برای میزبان راه دور، نام میزبان باید دقیقاً با --confirm-remote-host تکرار شود.
- اتصال فقط HTTPS است و هدایت HTTP به میزبان دیگر مسدود می‌شود.
- رمزها در فایل test_accounts.local.json ذخیره می‌شوند؛ این فایل در Git نادیده گرفته می‌شود و نباید ارسال یا منتشر شود.

## اجرا

در همین پوشه:

    python -m unittest -v
    python site_smoke_test.py --base-url https://YOUR-TEST-HOST.example/ --confirm-remote-host YOUR-TEST-HOST.example --count 1
    python site_smoke_test.py --base-url https://YOUR-TEST-HOST.example/ --confirm-remote-host YOUR-TEST-HOST.example --login-latest

برای میزبان loopback نیز HTTPS همچنان الزامی است. ابزار به‌صورت پیش‌فرض هیچ نشانی سایتی ندارد و هیچ آزمونی را خودکار اجرا نمی‌کند.
