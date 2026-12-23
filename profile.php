<?php
// Temporary profile diagnostics: write only to the host PHP error log; never expose details publicly.
$profile_diagnostic_id = uniqid('profile-', true);
error_log('[PROFILE_DIAG] start id=' . $profile_diagnostic_id);
register_shutdown_function(function () use ($profile_diagnostic_id) {
    $last_error = error_get_last();
    $fatal_types = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if ($last_error && in_array($last_error['type'], $fatal_types, true)) {
        error_log('[PROFILE_DIAG] fatal id=' . $profile_diagnostic_id
            . ' type=' . $last_error['type']
            . ' message=' . $last_error['message']
            . ' file=' . $last_error['file']
            . ' line=' . $last_error['line']);
    } else {
        error_log('[PROFILE_DIAG] shutdown id=' . $profile_diagnostic_id . ' without fatal PHP error');
    }
});
session_start();
include "db.php";
require_once __DIR__ . "/remember_device.php";

if (empty($_SESSION['user_id'])) {
    remember_device_try_login($conn);
}
if (empty($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_id = (int)$_SESSION['user_id'];

if (empty($_SESSION['remember_devices_csrf'])) {
    $_SESSION['remember_devices_csrf'] = bin2hex(random_bytes(32));
}
$remember_devices_csrf = $_SESSION['remember_devices_csrf'];

// جامعهٔ ویژهٔ منشور بنیادین؛ مقصد دکمهٔ پروفایل بر اساس نام دقیق جامعه پیدا می‌شود.
$charter_community_id = 0;
$charter_lookup = $conn->prepare("SELECT id FROM communities WHERE name=? ORDER BY id ASC LIMIT 1");
if ($charter_lookup) {
    $charter_name = 'منشور بنیادین';
    $charter_lookup->bind_param("s", $charter_name);
    if ($charter_lookup->execute()) {
        $charter_row = $charter_lookup->get_result()->fetch_assoc();
        $charter_community_id = (int)($charter_row['id'] ?? 0);
    }
    $charter_lookup->close();
}


// عضویت خودکار کاربران قدیمی نیز از زمان ورود به پروفایل در جامعه مرکزی تضمین می‌شود.
$central_name = 'دولت عشق';
$central_lookup = $conn->prepare("SELECT id FROM communities WHERE name=? ORDER BY id ASC LIMIT 1");
if ($central_lookup) {
    $central_lookup->bind_param("s", $central_name);
    if ($central_lookup->execute()) {
        $central_row = $central_lookup->get_result()->fetch_assoc();
        $central_id = (int)($central_row['id'] ?? 0);
        if ($central_id > 0) {
            $central_check = $conn->prepare("SELECT 1 FROM community_members WHERE community_id=? AND user_id=? LIMIT 1");
            if ($central_check) {
                $central_check->bind_param("ii", $central_id, $user_id);
                if ($central_check->execute() && !$central_check->get_result()->fetch_row()) {
                    $central_insert = $conn->prepare(
                        "INSERT INTO community_members (community_id, user_id)
                         SELECT ?, ? WHERE NOT EXISTS (
                             SELECT 1 FROM community_members WHERE community_id=? AND user_id=?
                         )"
                    );
                    if ($central_insert) {
                        $central_insert->bind_param("iiii", $central_id, $user_id, $central_id, $user_id);
                        if ($central_insert->execute() && $central_insert->affected_rows > 0) {
                            $count_update = $conn->prepare("UPDATE communities SET members_count=members_count+1 WHERE id=?");
                            if ($count_update) {
                                $count_update->bind_param("i", $central_id);
                                $count_update->execute();
                                $count_update->close();
                            }
                        }
                        $central_insert->close();
                    }
                }
                $central_check->close();
            }
        }
    }
    $central_lookup->close();
}
if (empty($_SESSION['community_duty_csrf'])) {
    $_SESSION['community_duty_csrf'] = bin2hex(random_bytes(32));
}
$community_duty_csrf = $_SESSION['community_duty_csrf'];

if (empty($_SESSION['community_hierarchy_csrf'])) {
    $_SESSION['community_hierarchy_csrf'] = bin2hex(random_bytes(32));
}
$community_hierarchy_csrf = $_SESSION['community_hierarchy_csrf'];

// دریافت مشخصات کاربر و تاریخ ایجاد حساب، در صورت وجود ستون
$user_has_created_at = false;
$created_at_check = $conn->query("SHOW COLUMNS FROM users LIKE 'created_at'");
if ($created_at_check) {
    $user_has_created_at = ($created_at_check->num_rows > 0);
    $created_at_check->close();
}
$user_fields = "username, phone, gender, education, job, age, city, resume";
if ($user_has_created_at) {
    $user_fields .= ", created_at";
}
$ust = $conn->prepare("SELECT $user_fields FROM users WHERE id=?");
if (!$ust) {
    error_log('[PROFILE_DIAG] user query prepare failed id=' . $profile_diagnostic_id . ' error=' . $conn->error);
    http_response_code(500);
    exit('در بارگذاری اطلاعات پروفایل خطایی رخ داد. لطفاً بعداً دوباره تلاش کنید.');
}
$ust->bind_param("i", $user_id);
if (!$ust->execute()) {
    error_log('[PROFILE_DIAG] user query execute failed id=' . $profile_diagnostic_id . ' error=' . $ust->error);
    $ust->close();
    http_response_code(500);
    exit('در بارگذاری اطلاعات پروفایل خطایی رخ داد. لطفاً بعداً دوباره تلاش کنید.');
}
$user = $ust->get_result()->fetch_assoc();
$ust->close();
if (!$user) {
    error_log('[PROFILE_DIAG] user row missing id=' . $profile_diagnostic_id . ' user_id=' . $user_id);
    http_response_code(500);
    exit('اطلاعات حساب کاربری پیدا نشد. لطفاً دوباره وارد شوید.');
}
error_log('[PROFILE_DIAG] user data loaded id=' . $profile_diagnostic_id);

// تبدیل تاریخ میلادی به شمسی
function profile_gregorian_to_jalali($gy, $gm, $gd) {
    $g_days_in_month = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    $jy = ($gy > 1600) ? 979 : 0;
    $gy -= ($gy > 1600) ? 1600 : 621;
    $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
    $days = 365 * $gy + (int)(($gy2 + 3) / 4) - (int)(($gy2 + 99) / 100)
        + (int)(($gy2 + 399) / 400) - 80 + $gd;
    for ($i = 0; $i < $gm - 1; $i++) $days += $g_days_in_month[$i];
    $jy += 33 * (int)($days / 12053);
    $days %= 12053;
    $jy += 4 * (int)($days / 1461);
    $days %= 1461;
    if ($days > 365) {
        $jy += (int)(($days - 1) / 365);
        $days = ($days - 1) % 365;
    }
    if ($days < 186) {
        $jm = 1 + (int)($days / 31);
        $jd = 1 + ($days % 31);
    } else {
        $days -= 186;
        $jm = 7 + (int)($days / 30);
        $jd = 1 + ($days % 30);
    }
    return [$jy, $jm, $jd];
}
function profile_persian_digits($value) {
    return strtr((string)$value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}

// بروزرسانی پروفایل
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    if (
        empty($_SESSION['community_duty_csrf']) ||
        !isset($_POST['csrf_token']) ||
        !is_string($_POST['csrf_token']) ||
        !hash_equals($_SESSION['community_duty_csrf'], $_POST['csrf_token'])
    ) {
        http_response_code(403);
        exit('درخواست معتبر نیست. صفحه را تازه‌سازی کنید و دوباره تلاش کنید.');
    }

    $gender = trim($_POST['gender'] ?? '');
    $education = trim($_POST['education'] ?? '');
    $job = trim($_POST['job'] ?? '');
    $age = intval($_POST['age'] ?? 0);
    $city = trim($_POST['city'] ?? '');
    $resume = trim($_POST['resume'] ?? '');

    $update_stmt = $conn->prepare("UPDATE users SET gender=?, education=?, job=?, age=?, city=?, resume=? WHERE id=?");
    $update_stmt->bind_param("sssissi", $gender, $education, $job, $age, $city, $resume, $user_id);
    $update_stmt->execute();
    $update_stmt->close();

    header("Location: profile.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>پروفایل کاربر</title>
<style>
/* --- کلی --- */
body {font-family:tahoma,sans-serif;background:#eef3f8;margin:0;padding:0;}
.container {max-width:900px;margin:0 auto;padding:10px;}
.box {background:#fff;border:1px solid #ccc;border-radius:10px;padding:15px;margin-bottom:15px;box-sizing:border-box;}
h2,h3 {margin-top:0;}
input, select, textarea, button {width:100%;padding:10px;margin-top:8px;border-radius:6px;border:1px solid #bbb;box-sizing:border-box;font-size:14px;}
button {background:#2065d1;color:#fff;cursor:pointer;border:none;margin-top:10px;font-size:15px;}
button.leave {background:#e63946;}
.community-action {display:flex;align-items:center;justify-content:center;width:100%;height:44px;min-height:44px;padding:0 10px;margin-top:10px;border:0;border-radius:6px;box-sizing:border-box;font-family:tahoma,sans-serif;font-size:15px;font-weight:bold;line-height:1;text-align:center;}
.enter-community {background:#7edb95;color:#124d25;cursor:pointer;}
.enter-community:hover {background:#68cf82;}
.community-management {margin-bottom:15px;}
.community-management > summary {display:block;cursor:pointer;list-style:none;padding:12px 14px;border-radius:8px;background:#2065d1;color:#fff;font-weight:bold;text-align:center;}
.community-management > summary::-webkit-details-marker {display:none;}
.community-management[open] > summary {margin-bottom:12px;}
.community-management .box {margin-bottom:10px;}
.community-select-native {position:absolute !important;width:1px !important;height:1px !important;opacity:0 !important;pointer-events:none !important;}
.community-picker {position:relative;width:100%;margin-top:8px;}
.community-picker-toggle {display:flex;justify-content:space-between;align-items:center;width:100%;padding:12px;background:#fff;color:#333;border:1px solid #bbb;border-radius:6px;text-align:right;}
.community-picker-list {position:absolute;z-index:20;top:100%;right:0;left:0;max-height:280px;overflow-y:auto;background:#fff;border:1px solid #bbb;border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,.12);}
.community-picker-option {display:flex;align-items:baseline;gap:10px;width:100%;padding:10px;text-align:right;background:#fff;color:#333;border-bottom:1px solid #eee;border-radius:0;margin:0;}
.community-picker-option:hover {background:#f4f7fb;}
.community-picker-option .community-name {font-size:17px;font-weight:bold;}
.community-picker-option .community-kind {font-size:12px;font-weight:normal;white-space:nowrap;}
.community-picker-option.independent-community .community-name,.community-picker-option.independent-community .community-kind {color:#d97706;}
.community-picker-option.child-community .community-name,.community-picker-option.child-community .community-kind {color:#1769c2;}
.leave-community-form {display:block !important;width:100%;margin:0 !important;padding:0;}
.leave-community-form button.leave {display:flex;width:100%;height:44px;min-height:44px;padding:0 10px;margin-top:10px;align-items:center;justify-content:center;box-sizing:border-box;line-height:1;}
button.edit {background:#2a9d8f;margin-bottom:10px;}
a {text-decoration:none;color:#2065d1;font-weight:bold;}
.profile-quick-menu{position:absolute;top:0;left:0;z-index:30;}
.profile-header-bottom{position:absolute !important;left:0 !important;right:auto !important;bottom:0 !important;top:auto !important;z-index:40 !important;display:flex !important;align-items:center !important;justify-content:flex-start !important;width:auto !important;height:44px !important;margin:0 !important;padding:0 !important;transform:none !important;}.profile-header-bottom .profile-header-search{position:static !important;left:auto !important;right:auto !important;bottom:auto !important;top:auto !important;z-index:auto !important;display:inline-flex !important;margin:0 !important;width:auto !important;transform:none !important;}
@media (min-width:601px){.profile-header{position:relative;min-height:104px;}.profile-header-bottom{left:0 !important;right:auto !important;bottom:0 !important;}}
@media (max-width:600px){.profile-header{position:relative;min-height:104px;}.profile-header-bottom{left:0 !important;right:auto !important;bottom:0 !important;}}
/* تثبیت مستقل چیدمان سربرگ؛ جلوگیری از بازنویسی توسط قواعد عمومی موبایل */
.container > .box:first-of-type > .profile-header{position:relative !important;display:block !important;min-height:104px !important;height:104px !important;}
.container > .box:first-of-type > .profile-header > .profile-quick-menu{position:absolute !important;top:0 !important;left:0 !important;right:auto !important;}
.container > .box:first-of-type > .profile-header > .profile-header-bottom{position:absolute !important;left:0 !important;right:auto !important;top:auto !important;bottom:0 !important;z-index:40 !important;}.container > .box:first-of-type > .profile-header > .profile-header-bottom > .profile-header-search{position:static !important;}
.profile-quick-menu>summary{display:flex;align-items:center;justify-content:center;list-style:none;cursor:pointer;width:48px;height:48px;border-radius:9px;background:#fff;color:#2065d1;border:1px solid #d5deea;font-size:0;box-shadow:0 2px 7px rgba(0,0,0,.08);}
.profile-quick-menu>summary::-webkit-details-marker{display:none;}
.profile-quick-menu>summary::before{content:"☰";font-size:30px;line-height:1;}
.profile-quick-menu-items{position:absolute;top:56px;left:0;right:auto;width:min( min(300px, calc(100vw - 36px)), 300px);max-height:calc(100vh - 80px);max-height:calc(100dvh - 80px);overflow-y:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:8px;padding:10px;background:#fff;border:1px solid #dce4ee;border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.18);}
.profile-communities-menu{width:100%;margin:0;}
.profile-communities-menu>summary{display:block;box-sizing:border-box;width:100%;padding:12px 10px;border:0;border-radius:8px;background:#6741a5;color:#fff;text-align:center;font-family:tahoma,sans-serif;font-size:14px;font-weight:bold;line-height:1.7;cursor:pointer;list-style:none;}
.profile-communities-menu>summary::-webkit-details-marker{display:none;}
.profile-communities-menu[open]{padding:6px;background:#f7f9fc;border-radius:9px;}
.profile-communities-menu-content>.box{max-width:100%;box-sizing:border-box;padding:10px;margin:8px 0;box-shadow:none;}
.profile-communities-menu-content>.box>details>summary{line-height:1.7;}
.profile-quick-menu-items a,.profile-quick-menu-items button{display:block;width:100%;box-sizing:border-box;margin:0;padding:12px 10px;border:0;border-radius:8px;background:#2065d1;color:#fff;text-align:center;font-family:tahoma,sans-serif;font-size:14px;font-weight:bold;line-height:1.7;text-decoration:none;}
.profile-quick-menu-items a:nth-child(1){background:#6741a5;}
.profile-quick-menu-items a:nth-child(2){background:#176b56;}
.profile-quick-menu-items a:nth-child(3){background:#287a55;}
.profile-quick-menu-items a:nth-child(4){background:#1769aa;}
.profile-quick-menu-items button.edit{background:#2a9d8f;}
.profile-quick-menu-items details.community-management{width:100%;margin:0;padding:0;border:0;background:transparent;}
.profile-quick-menu-items details.community-management>summary{display:block;box-sizing:border-box;width:100%;padding:12px 10px;border:0;border-radius:8px;background:#2065d1;color:#fff;text-align:center;font-family:tahoma,sans-serif;font-size:14px;font-weight:bold;line-height:1.7;cursor:pointer;list-style:none;}
.profile-quick-menu-items details.community-management>summary::-webkit-details-marker{display:none;}
.profile-quick-menu-items details.community-management[open]{background:#f7f9fc;padding:6px;border-radius:9px;}
.profile-quick-menu-items details.community-management[open]>.box{max-width:100%;box-sizing:border-box;}

.profile-communities-page .community-create-link{display:block;box-sizing:border-box;width:100%;margin:0 0 10px;padding:12px 14px;border-radius:8px;background:#2065d1;color:#fff;text-align:center;text-decoration:none;font-family:tahoma,sans-serif;font-size:15px;font-weight:bold;line-height:1.7;}
.profile-communities-page .community-management{width:100%;margin:0 0 10px;padding:0;border:0;background:transparent;}
.profile-communities-page .community-management>summary{display:block;box-sizing:border-box;width:100%;padding:12px 14px;border:0;border-radius:8px;background:#176b56;color:#fff;text-align:center;font-family:tahoma,sans-serif;font-size:15px;font-weight:bold;line-height:1.7;cursor:pointer;list-style:none;}
.profile-communities-page .community-management>summary::-webkit-details-marker{display:none;}
.profile-communities-page .community-management[open]{padding:6px;background:#f7f9fc;border-radius:9px;}
/* دکمهٔ جوامع بیرون از منوی سه‌خط و در ابتدای محتوای پروفایل */
.profile-communities-page{display:block;width:100%;margin:12px 0 16px;}
.profile-communities-page>summary{min-height:48px;display:flex;align-items:center;justify-content:center;box-sizing:border-box;padding:12px 14px;font-size:15px;}
.profile-communities-page .profile-communities-menu-content{padding-top:8px;}
@media (max-width:600px){.profile-communities-page{margin:10px 0 14px;}.profile-communities-page>summary{min-height:48px;font-size:16px;}}

/* --- آکاردئون جوامع --- */
.accordion {cursor:pointer;padding:10px;border:1px solid #ccc;border-radius:6px;background:#f8f8f8;margin-bottom:6px;transition:background 0.3s;font-weight:bold;font-size:14px;}
.accordion:hover {background:#e7e7e7;}
.accordion.active {background:#d4f7d4;}
.panel {padding:10px 12px;display:none;border:1px solid #ccc;border-radius:6px;margin-bottom:8px;background:#fffbe6;font-size:14px;}
.panel form {display:inline-block;margin-right:8px;}
.edit-form {display:none;margin-top:10px;}
.communities-box {max-height:400px;overflow-y:auto;border:1px solid #ccc;border-radius:10px;padding:8px;background:#fdfdfd;}

/* --- درخت جوامع --- */
.community-tree{list-style:none;margin:0;padding:0;}
.community-tree ul{list-style:none;margin:7px 0 7px 0;padding-right:22px;border-right:2px solid #d8e2ef;}
.community-tree-item{margin:7px 0;}
.community-tree-link{display:flex;align-items:center;gap:8px;padding:9px 11px;border:1px solid #dce5ef;border-radius:7px;background:#fbfdff;color:#263b53;font-weight:normal;}
.community-tree-link:hover{background:#edf5ff;}
.community-tree-root>.community-tree-link{background:#f0f6ff;font-weight:bold;border-color:#b9d1ee;}
.community-tree-icon{flex:0 0 auto;color:#b88719;}
.community-tree-empty{color:#667085;font-size:14px;}

/* --- واکنشگرایی موبایل: چیدمان خوانا و لمس آسان --- */
@media (max-width:600px){
    .container{width:100%;max-width:100%;padding:8px;box-sizing:border-box;}
    .box{padding:12px;border-radius:12px;margin-bottom:12px;border-color:#dbe3ed;box-shadow:0 2px 8px rgba(25,45,70,.045);}
    h2{font-size:19px;line-height:1.6;}
    h3{font-size:17px;line-height:1.7;margin-bottom:10px;}
    p{line-height:1.9;overflow-wrap:anywhere;}
    input,select,textarea,button{font-size:16px;padding:12px;min-height:46px;}
    textarea{min-height:110px;line-height:1.8;}
    label{display:block;line-height:1.8;margin-top:10px;}
    .container > .box:first-of-type > div:first-child{
        min-height:92px;
        display:grid !important;grid-template-columns:1fr 1fr;gap:8px !important;
        align-items:stretch !important;margin-bottom:10px !important;
    }
    .container > .box:first-of-type > div:first-child h2{grid-column:1/-1;margin-bottom:2px !important;}
    .container > .box:first-of-type > div:first-child a{white-space:normal !important;text-align:center;padding:10px 7px !important;line-height:1.6;}
    .container > .box:first-of-type > a{line-height:1.7;padding:11px !important;}
    button.edit{width:100%;min-height:46px;}
    .community-management{margin:0 0 12px;}
    .community-management > summary{
        min-height:48px;display:flex;align-items:center;justify-content:center;
        padding:12px;line-height:1.7;font-size:16px;
    }
    .community-management[open] > summary{margin-bottom:8px;}
    .community-management .box{padding:10px;margin-bottom:8px;box-shadow:none;}
    .community-picker-toggle{min-height:48px;}
    .community-picker-list{max-height:45vh;}
    .community-picker-option{min-height:48px;flex-wrap:wrap;align-items:center;gap:4px 9px;}
    .community-picker-option .community-name{font-size:16px;}
    .community-picker-option .community-kind{white-space:normal;}
    .communities-box{max-height:55vh;padding:7px;border-radius:9px;}
    .accordion{font-size:15px;line-height:1.7;padding:12px;margin-bottom:7px;}
    .panel{padding:10px;font-size:14px;line-height:1.9;}
    .community-action,.leave-community-form button.leave{height:auto;min-height:46px;font-size:15px;padding:10px;line-height:1.6;}
    .community-tree ul{padding-right:14px;}
    .community-tree-link{padding:11px 9px;line-height:1.7;overflow-wrap:anywhere;}
    #community-parent-voting > details > summary{line-height:1.7;padding:12px !important;}
    #community-parent-voting select{white-space:normal;}
    .container > div:last-child{padding:8px 0 18px;}
}
</style>
<script>
function toggleEditForm() {
    const form = document.getElementById('editForm');
    form.style.display = (form.style.display === 'block') ? 'none' : 'block';
}
function toggleCommunityTree() {
    const panel = document.getElementById('communityTreePanel');
    const button = document.getElementById('communityTreeToggle');
    const isOpen = panel.style.display === 'block';
    panel.style.display = isOpen ? 'none' : 'block';
    button.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
    button.textContent = isOpen ? '🌳 نمایش درخت جوامع' : '🌳 بستن درخت جوامع';
}
document.addEventListener("DOMContentLoaded", function() {
    const communitySelect = document.getElementById("joinCommunitySelect");
    const pickerToggle = document.getElementById("communityPickerToggle");
    const pickerList = document.getElementById("communityPickerList");
    if (communitySelect && pickerToggle && pickerList) {
        pickerToggle.addEventListener("click", function() {
            pickerList.hidden = !pickerList.hidden;
        });
        if (communitySelect.value) {
            const selectedOption = pickerList.querySelector('.community-picker-option[data-value="' + communitySelect.value + '"]');
            if (selectedOption) {
                pickerToggle.textContent = selectedOption.querySelector(".community-name").textContent.replace(/^□\s*/, "");
            }
        }
        pickerList.querySelectorAll(".community-picker-option").forEach(function(option) {
            option.addEventListener("click", function() {
                communitySelect.value = this.dataset.value;
                pickerToggle.textContent = this.querySelector(".community-name").textContent.replace(/^□\\s*/, "");
                pickerList.hidden = true;
            });
        });
        document.addEventListener("click", function(event) {
            if (!event.target.closest("#communityPicker")) pickerList.hidden = true;
        });
    }
    const acc = document.getElementsByClassName("accordion");
    for (let i=0;i<acc.length;i++){
        acc[i].addEventListener("click",function(){
            this.classList.toggle("active");
            const panel = this.nextElementSibling;
            panel.style.display = (panel.style.display==="block")?"none":"block";
        });
    }
});
</script>
</head>
<body>
<div class="container">

<!-- پروفایل -->
<div class="box">
<div class="profile-header" style="position:relative;display:block;min-height:92px;margin-bottom:10px;">
<h2 style="margin:0;">پروفایل</h2>
<details class="profile-quick-menu">
<summary aria-label="باز کردن منوی پروفایل" title="منوی پروفایل">☰</summary>
<nav class="profile-quick-menu-items" aria-label="دسترسی‌های پروفایل">
<a href="community.php?id=<?= (int)$charter_community_id ?>">📜 منشور بنیادین سامانه</a>
<a href="knowledge_library.php">📚 کتابخانه دانش جمعی</a>
<a href="expertise.php">🎓 شایستگی تخصصی</a>
<a href="stats.php">📊 آمار سامانه</a>
<button type="button" class="edit" onclick="toggleEditForm()">✏️ تکمیل و ویرایش پروفایل</button>

<details class="profile-communities-menu" id="profile-communities-menu">
<summary>👥 جوامع</summary>
<div class="profile-communities-menu-content">
<a href="create_community_page.php" class="community-create-link">➕ ایجاد جامعه</a>
<!-- رأی‌گیری عمومی دربارهٔ جایگاه جوامع -->
<div class="box" id="community-parent-voting">
<details>
<summary style="display:block;cursor:pointer;background:#2065d1;color:#fff;border-radius:7px;padding:12px;text-align:center;font-weight:bold;list-style:none;">🗳️ رأی‌گیری دربارهٔ جایگاه جوامع</summary>
<div style="padding-top:10px;">
<p style="font-size:13px;line-height:1.9;color:#596579;">فقط اعضای هر جامعه حق رأی دارند. فهرست رأی‌دهندگان در آغاز هر دور ثابت می‌شود؛ مهلت هر دور ۷ روز است و رأی تا پایان مهلت قابل تغییر خواهد بود. تغییر جایگاه فقط با مشارکت حداقل نصف اعضا (و دست‌کم دو نفر) و موافقت حداقل دوسوم آرای معتبر انجام می‌شود.</p>
<?php
 $hierarchy_rounds_check = $conn->query("SHOW TABLES LIKE 'community_parent_vote_rounds'");
$hierarchy_electorate_check = $conn->query("SHOW TABLES LIKE 'community_parent_vote_electorate'");
$hierarchy_round_votes_check = $conn->query("SHOW TABLES LIKE 'community_parent_round_votes'");
$hierarchy_votes_ready = $hierarchy_rounds_check && $hierarchy_rounds_check->num_rows > 0
    && $hierarchy_electorate_check && $hierarchy_electorate_check->num_rows > 0
    && $hierarchy_round_votes_check && $hierarchy_round_votes_check->num_rows > 0;
foreach ([$hierarchy_rounds_check, $hierarchy_electorate_check, $hierarchy_round_votes_check] as $check_result) {
    if ($check_result) $check_result->close();
}
$hierarchy_communities = [];
$hierarchy_parent_map = [];
$hierarchy_rounds = [];
$hierarchy_vote_counts = [];
$hierarchy_user_votes = [];
if ($hierarchy_votes_ready) {
    $hres = $conn->query("SELECT id, name, parent_community_id FROM communities ORDER BY name");
    if ($hres) {
        while ($hr = $hres->fetch_assoc()) {
            $hr['id'] = (int)$hr['id'];
            $hr['parent_community_id'] = $hr['parent_community_id'] === null ? 0 : (int)$hr['parent_community_id'];
            $hierarchy_communities[] = $hr;
            $hierarchy_parent_map[$hr['id']] = $hr['parent_community_id'];
        }
        $hres->free();
    }
    $round_query = $conn->query("SELECT r.*, (r.deadline <= NOW()) AS is_expired FROM community_parent_vote_rounds r
        INNER JOIN (SELECT community_id, MAX(id) AS latest_id FROM community_parent_vote_rounds GROUP BY community_id) latest
        ON latest.latest_id = r.id");
    if ($round_query) {
        while ($rr = $round_query->fetch_assoc()) $hierarchy_rounds[(int)$rr['community_id']] = $rr;
        $round_query->free();
    }
    $vc = $conn->query("SELECT v.round_id, v.parent_community_id, COUNT(*) AS vote_count
        FROM community_parent_round_votes v
        INNER JOIN (SELECT community_id, MAX(id) AS latest_id FROM community_parent_vote_rounds GROUP BY community_id) latest
        ON latest.latest_id = v.round_id
        GROUP BY v.round_id, v.parent_community_id");
    if ($vc) {
        while ($vr = $vc->fetch_assoc()) {
            $rid = (int)$vr['round_id'];
            $pid = $vr['parent_community_id'] === null ? 0 : (int)$vr['parent_community_id'];
            $hierarchy_vote_counts[$rid][$pid] = (int)$vr['vote_count'];
        }
        $vc->free();
    }
    $uv = $conn->prepare("SELECT r.community_id, v.parent_community_id FROM community_parent_round_votes v
        JOIN community_parent_vote_rounds r ON r.id=v.round_id
        JOIN (SELECT community_id, MAX(id) AS latest_id FROM community_parent_vote_rounds GROUP BY community_id) latest
          ON latest.latest_id=r.id WHERE v.user_id=?");
    if ($uv) {
        $uv->bind_param("i", $user_id);
        if ($uv->execute()) {
            $uvr = $uv->get_result();
            while ($vr = $uvr->fetch_assoc()) $hierarchy_user_votes[(int)$vr['community_id']] = $vr['parent_community_id'] === null ? 0 : (int)$vr['parent_community_id'];
        }
        $uv->close();
    }
}
?>
<?php if (!$hierarchy_votes_ready): ?>
<p style="font-size:13px;line-height:1.9;color:#b42318;">ساختار دورهای رأی‌گیری هنوز در پایگاه داده نصب نشده است. پس از اجرای migration مربوط به رأی‌گیری جایگاه جوامع، این بخش فعال می‌شود.</p>
<?php elseif (empty($hierarchy_communities)): ?>
<p>هنوز جامعه‌ای برای رأی‌گیری وجود ندارد.</p>
<?php else: ?>
<?php if (($_GET['hierarchy_status'] ?? '') === 'voted'): ?>
<p style="color:#18794e;font-size:13px;">رأی شما در دور جاری ثبت شد. نتیجه فقط پس از پایان مهلت و بررسی حدنصاب اعمال می‌شود.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'cycle'): ?>
<p style="color:#b42318;font-size:13px;">این گزینه می‌تواند چرخه در ساختار جوامع ایجاد کند و قابل رأی‌دادن نیست.</p>
<?php elseif (in_array(($_GET['hierarchy_status'] ?? ''), ['insufficient', 'rejected'], true)): ?>
<p style="color:#b42318;font-size:13px;">دور رأی‌گیری پایان یافت اما شرایط لازم برای تغییر جایگاه جامعه فراهم نشد؛ جایگاه فعلی حفظ شد.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'approved'): ?>
<p style="color:#18794e;font-size:13px;">دور رأی‌گیری با شرایط مقرر تصویب شد و جایگاه جامعه به‌روزرسانی گردید.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'law_review_pending'): ?>
<p style="color:#8a4b08;font-size:13px;">تغییر جایگاه فعلاً متوقف شد؛ بررسی حقوقی یک یا چند قانون مرتبط در جریان است. پس از تکمیل بررسی، می‌توانید دوباره رأی‌گیری جایگاه را نهایی کنید تا تعارض یا نقص در بررسی قوانین ایجاد نشود.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'already_finalized'): ?>
<p style="color:#596579;font-size:13px;">این دور قبلاً نهایی شده است؛ صفحه را تازه‌سازی کنید تا وضعیت دور بعدی را ببینید.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'round_expired'): ?>
<p style="color:#8a4b08;font-size:13px;">مهلت رأی‌گیری تمام شده است؛ صفحه را تازه‌سازی کنید تا نتیجه نهایی شود.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'not_expired'): ?>
<p style="color:#8a4b08;font-size:13px;">مهلت رأی‌گیری هنوز تمام نشده است؛ فعلاً امکان نهایی‌سازی وجود ندارد.</p>
<?php elseif (($_GET['hierarchy_status'] ?? '') === 'schema'): ?>
<p style="color:#b42318;font-size:13px;">ساختار جدید رأی‌گیری در پایگاه داده نصب نشده است.</p>
<?php endif; ?>
<?php foreach ($hierarchy_communities as $hc): ?>
<?php
$cid = (int)$hc['id'];
$round_info = $hierarchy_rounds[$cid] ?? null;
$round_id = $round_info ? (int)$round_info['id'] : 0;
$counts_for_community = $round_id > 0 ? ($hierarchy_vote_counts[$round_id] ?? []) : [];
$total_community_votes = array_sum($counts_for_community);
$round_is_open = $round_info && $round_info['status'] === 'open' && (int)$round_info['is_expired'] === 0;
$current_vote = ($round_is_open && array_key_exists($cid, $hierarchy_user_votes))
    ? $hierarchy_user_votes[$cid] : $hc['parent_community_id'];
$current_parent_id = $hc['parent_community_id'];
$member_stmt = $conn->prepare("SELECT 1 FROM community_members WHERE community_id=? AND user_id=? LIMIT 1");
$is_hierarchy_member = false;
if ($member_stmt) {
    $member_stmt->bind_param("ii", $cid, $user_id);
    if ($member_stmt->execute()) $is_hierarchy_member = (bool)$member_stmt->get_result()->fetch_row();
    $member_stmt->close();
}
$is_hierarchy_voter = $is_hierarchy_member;
if ($round_info && $round_info['status'] === 'open' && (int)$round_info['is_expired'] === 0) {
    $elector_check = $conn->prepare(
        "SELECT 1 FROM community_parent_vote_electorate WHERE round_id=? AND user_id=? LIMIT 1"
    );
    $is_hierarchy_voter = false;
    if ($elector_check) {
        $elector_check->bind_param("ii", $round_id, $user_id);
        if ($elector_check->execute()) $is_hierarchy_voter = (bool)$elector_check->get_result()->fetch_row();
        $elector_check->close();
    }
}
$current_parent_name = 'مستقل';
foreach ($hierarchy_communities as $candidate_row) {
    if ((int)$candidate_row['id'] === $current_parent_id && $current_parent_id > 0) {
        $current_parent_name = $candidate_row['name'];
        break;
    }
}
?>
<div style="border:1px solid #dce5ef;border-radius:8px;padding:10px;margin:10px 0;background:#fbfdff;">
<strong><?= htmlspecialchars($hc['name'], ENT_QUOTES, 'UTF-8') ?></strong>
<div style="font-size:12px;color:#596579;margin:4px 0 8px;line-height:1.8;">
جایگاه فعلی: <strong><?= htmlspecialchars($current_parent_name, ENT_QUOTES, 'UTF-8') ?></strong>
— رأی‌های ثبت‌شده در این دور: <?= $total_community_votes ?>
</div>
<?php if ($round_is_open): ?>
<div style="font-size:12px;color:#596579;margin:4px 0 8px;line-height:1.8;">
مهلت پایان: <?= htmlspecialchars($round_info['deadline'], ENT_QUOTES, 'UTF-8') ?> —
مشارکت لازم: <?= (int)$round_info['quorum_required'] ?> از <?= (int)$round_info['electorate_count'] ?> عضو
</div>
<?php elseif ($round_info && $round_info['status'] === 'open'): ?>
<p style="font-size:12px;color:#8a4b08;">مهلت این دور گذشته است؛ با نخستین درخواست بعدی، نتیجه نهایی می‌شود.</p>
<?php else: ?>
<p style="font-size:12px;color:#596579;">برای آغاز دور بعدی، یکی از اعضا می‌تواند رأی خود را ثبت کند؛ مهلت دور جدید ۷ روز خواهد بود.</p>
<?php endif; ?>
<?php if ($is_hierarchy_voter || ($round_info && $round_info['status'] === 'open' && (int)$round_info['is_expired'] === 1)): ?>
<form method="post" action="set_community_parent.php" style="margin:0;">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($community_hierarchy_csrf, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="community_id" value="<?= $cid ?>">
<input type="hidden" name="return_to" value="profile">
<input type="hidden" name="action" value="<?= ($round_info && $round_info['status'] === 'open' && (int)$round_info['is_expired'] === 1) ? 'finalize' : 'vote' ?>">
<label style="font-size:13px;display:block;">نظر شما دربارهٔ جایگاه این جامعه</label>
<select name="parent_community_id" required>
<option value="0" <?= $current_vote === 0 ? 'selected' : '' ?>>جامعهٔ مستقل (<?= (int)($counts_for_community[0] ?? 0) ?> رأی)</option>
<?php foreach ($hierarchy_communities as $candidate): ?>
<?php
$pid = (int)$candidate['id'];
if ($pid === $cid) continue;
$is_descendant = false;
$cursor = $pid;
$seen = [];
while ($cursor > 0 && isset($hierarchy_parent_map[$cursor]) && !isset($seen[$cursor])) {
    if ($cursor === $cid) { $is_descendant = true; break; }
    $seen[$cursor] = true;
    $cursor = (int)$hierarchy_parent_map[$cursor];
}
if ($is_descendant) continue;
?>
<option value="<?= $pid ?>" <?= $current_vote === $pid ? 'selected' : '' ?>>زیرمجموعهٔ <?= htmlspecialchars($candidate['name'], ENT_QUOTES, 'UTF-8') ?> (<?= (int)($counts_for_community[$pid] ?? 0) ?> رأی)</option>
<?php endforeach; ?>
</select>
<button type="submit" style="margin-top:7px;background:#facc15;color:#3b2f00;"><?= ($round_info && $round_info['status'] === 'open' && (int)$round_info['is_expired'] === 1) ? 'بررسی و نهایی‌کردن دور پایان‌یافته' : 'ثبت / تغییر رأی' ?></button>
</form>
<?php else: ?>
<p style="font-size:12px;color:#8a4b08;">
<?php if ($is_hierarchy_member && $round_info && $round_info['status'] === 'open'): ?>
عضویت شما پس از آغاز این دور ثبت شده است؛ می‌توانید در دور بعدی رأی بدهید.
<?php else: ?>
ثبت رأی فقط برای اعضای جامعه امکان‌پذیر است.
<?php endif; ?>
</p>
<?php endif; ?>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>
</details>
</div>

<!-- درخت ساختار همه جوامع؛ بسته به‌صورت پیش‌فرض برای صرفه‌جویی در فضا -->
<div class="box">
<button type="button" id="communityTreeToggle" class="tree-toggle" aria-expanded="false" aria-controls="communityTreePanel" onclick="toggleCommunityTree()">🌳 نمایش درخت جوامع</button>
<div id="communityTreePanel" style="display:none">
<p style="font-size:13px;color:#667085;line-height:1.9">جوامع مستقل در سطح اصلی و جوامع زیرمجموعه در زیر جامعهٔ مادر نمایش داده می‌شوند. برای ورود به هر جامعه، روی نام آن بزنید.</p>
<div class="communities-box">
<?php
$tree_result = $conn->query("SELECT id, name, parent_community_id FROM communities ORDER BY name");
$tree_rows = [];
$tree_children = [];
if ($tree_result) {
    while ($tr = $tree_result->fetch_assoc()) {
        $tr['id'] = (int)$tr['id'];
        $tr['parent_community_id'] = ($tr['parent_community_id'] === null) ? null : (int)$tr['parent_community_id'];
        $tree_rows[$tr['id']] = $tr;
    }
    $tree_result->free();
}
foreach ($tree_rows as $tr) {
    $parent_id = $tr['parent_community_id'];
    if ($parent_id !== null && isset($tree_rows[$parent_id]) && $parent_id !== $tr['id']) {
        $tree_children[$parent_id][] = $tr;
    } else {
        $tree_children[0][] = $tr;
    }
}
$render_community_tree = function($parent_id, $depth = 0, $ancestors = []) use (&$render_community_tree, &$tree_children, &$tree_rows) {
    $items = $tree_children[$parent_id] ?? [];
    if (!$items) return;
    echo '<ul class="community-tree' . ($depth === 0 ? ' community-tree-roots' : '') . '">';
    foreach ($items as $item) {
        $id = (int)$item['id'];
        if (isset($ancestors[$id])) continue;
        $next_ancestors = $ancestors;
        $next_ancestors[$id] = true;
        $has_children = !empty($tree_children[$id]);
        echo '<li class="community-tree-item' . ($depth === 0 ? ' community-tree-root' : '') . '">';
        echo '<a class="community-tree-link" href="community.php?id=' . $id . '">';
        echo '<span class="community-tree-icon" aria-hidden="true">' . ($has_children ? '▣' : '▪') . '</span>';
        echo '<span>' . htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') . '</span>';
        echo '</a>';
        if ($has_children) $render_community_tree($id, $depth + 1, $next_ancestors);
        echo '</li>';
    }
    echo '</ul>';
};
if (empty($tree_rows)) {
    echo '<p class="community-tree-empty">هنوز جامعه‌ای ایجاد نشده است.</p>';
} else {
    $render_community_tree(0);
}
?>
</div>
</div>
</div>

<!-- جوامع من؛ بسته به‌صورت پیش‌فرض برای صرفه‌جویی در فضا -->
<div class="box" id="my-communities">
<details>
<summary style="display:block;cursor:pointer;background:#2065d1;color:#fff;border-radius:7px;padding:12px;text-align:center;font-weight:bold;list-style:none;">👥 جوامع من</summary>
<div style="padding-top:10px;">
<div class="communities-box">
<?php
$mq = $conn->prepare("
SELECT c.id, c.name, c.approach, c.members_count
FROM community_members m
JOIN communities c ON m.community_id=c.id
WHERE m.user_id=?
ORDER BY c.name
");
$mq->bind_param("i",$user_id);
$mq->execute();
$user_comms = $mq->get_result();
$mq->close();

// نمایش پیشنهاد دارای بیشترین رأی معقولیت در بخش جوامع من.
$duties_tables_ready = false;
$duties_table_check = $conn->query("SHOW TABLES LIKE 'community_duties'");
$duty_votes_table_check = $conn->query("SHOW TABLES LIKE 'community_duty_votes'");
if ($duties_table_check && $duty_votes_table_check) {
    $duties_tables_ready = ($duties_table_check->num_rows > 0 && $duty_votes_table_check->num_rows > 0);
}
if ($duties_table_check) $duties_table_check->close();
if ($duty_votes_table_check) $duty_votes_table_check->close();

if($user_comms->num_rows>0):
    while($uc=$user_comms->fetch_assoc()):
        $top_duty = null;
        if ($duties_tables_ready) {
            $top_q = $conn->prepare("
                SELECT d.id, d.content, d.created_at, COUNT(v.user_id) AS vote_count
                FROM community_duties d
                LEFT JOIN community_duty_votes v ON v.proposal_id=d.id AND v.community_id=d.community_id
                WHERE d.community_id=?
                GROUP BY d.id, d.content, d.created_at
                HAVING COUNT(v.user_id) > 0
                ORDER BY vote_count DESC, d.id ASC
                LIMIT 1
            ");
            if ($top_q) {
                $top_q->bind_param("i", $uc['id']);
                $top_q->execute();
                $top_duty = $top_q->get_result()->fetch_assoc();
                $top_q->close();
            }

        }
?>
<div class="accordion"><?= htmlspecialchars($uc['name'], ENT_QUOTES, 'UTF-8') ?></div>
<div class="panel">
<?php if ($top_duty): ?>
<p><strong>وظایف و رویکردها:</strong><br><?= nl2br(htmlspecialchars($top_duty['content'], ENT_QUOTES, 'UTF-8')) ?></p>
<?php else: ?>
<p><strong>وظایف و رویکردها:</strong> <?= nl2br(htmlspecialchars((string)$uc['approach'], ENT_QUOTES, 'UTF-8')) ?></p>
<?php endif; ?>
<p><strong>تعداد اعضا:</strong> <?= (int)$uc['members_count'] ?></p>
<div style="margin-top:8px;">
<a href="community.php?id=<?= (int)$uc['id'] ?>" class="community-action enter-community">🚪 ورود به جامعه</a>
<form class="leave-community-form" action="leave_community.php" method="post" onsubmit="return confirm('آیا مطمئن هستید؟');">
<input type="hidden" name="community_id" value="<?= (int)$uc['id'] ?>">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($community_duty_csrf, ENT_QUOTES, 'UTF-8') ?>">
<button type="submit" class="community-action leave">🚫 ترک جامعه</button>
</form>
</div>
</div>
<?php endwhile; else: ?>
<p>هنوز عضو هیچ جامعه‌ای نیستید.</p>
<?php endif; ?>
</div>
</div>
</details>
</div>
</div>
</details>
</nav>
</details>
<div class="profile-header-bottom"><a href="search.php" class="profile-header-search" style="display:inline-flex;align-items:center;justify-content:center;gap:6px;background:#1769aa;color:#fff;text-decoration:none;padding:9px 13px;border-radius:8px;font-size:14px;font-weight:bold;white-space:nowrap;">🔎 سرچ</a></div>
</div>
<div id="editForm" class="edit-form">
<form method="post" action="">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($community_duty_csrf, ENT_QUOTES, 'UTF-8') ?>">
<input type="hidden" name="update_profile" value="1">

<label>جنسیت</label>
<select name="gender">
<option value="" <?= $user['gender']==''?'selected':'' ?>>انتخاب کنید</option>
<option value="مرد" <?= $user['gender']=='مرد'?'selected':'' ?>>مرد</option>
<option value="زن" <?= $user['gender']=='زن'?'selected':'' ?>>زن</option>
<option value="دیگر" <?= $user['gender']=='دیگر'?'selected':'' ?>>دیگر</option>
</select>

<label>تحصیلات</label>
<select name="education">
<option value="" <?= $user['education']==''?'selected':'' ?>>انتخاب کنید</option>
<option value="دیپلم" <?= $user['education']=='دیپلم'?'selected':'' ?>>دیپلم</option>
<option value="کارشناسی" <?= $user['education']=='کارشناسی'?'selected':'' ?>>کارشناسی</option>
<option value="کارشناسی ارشد" <?= $user['education']=='کارشناسی ارشد'?'selected':'' ?>>کارشناسی ارشد</option>
<option value="دکتری" <?= $user['education']=='دکتری'?'selected':'' ?>>دکتری</option>
</select>

<label>شغل</label>
<input type="text" name="job" value="<?= htmlspecialchars($user['job']) ?>" placeholder="مثال: مهندس نرم‌افزار">

<label>سن</label>
<input type="number" name="age" value="<?= (int)$user['age'] ?>" min="10" max="120" placeholder="مثال: 30">

<label>شهر</label>
<input type="text" name="city" value="<?= htmlspecialchars($user['city']) ?>" placeholder="مثال: تهران">

<label>رزومه</label>
<textarea name="resume" rows="6" maxlength="3000" placeholder="حداکثر 500 کلمه"><?= htmlspecialchars($user['resume']) ?></textarea>

<button type="submit">ذخیره تغییرات</button>
</form>
</div>

<?php if (!empty($user['created_at']) && ($profile_created_timestamp = strtotime($user['created_at'])) !== false): ?>
<?php [$profile_jy, $profile_jm, $profile_jd] = profile_gregorian_to_jalali((int)date('Y', $profile_created_timestamp), (int)date('n', $profile_created_timestamp), (int)date('j', $profile_created_timestamp)); ?>
<p><strong>تاریخ ایجاد پروفایل:</strong> <?= profile_persian_digits(sprintf('%04d/%02d/%02d', $profile_jy, $profile_jm, $profile_jd)) ?></p>
<?php endif; ?>
<p><strong>نام کاربری:</strong> <?= htmlspecialchars($user['username']) ?></p>
<p><strong>شماره همراه:</strong> <?= htmlspecialchars($user['phone']) ?></p>
<?php if($user['gender']): ?><p><strong>جنسیت:</strong> <?= htmlspecialchars($user['gender']) ?></p><?php endif; ?>
<?php if($user['education']): ?><p><strong>تحصیلات:</strong> <?= htmlspecialchars($user['education']) ?></p><?php endif; ?>
<?php if($user['job']): ?><p><strong>شغل:</strong> <?= htmlspecialchars($user['job']) ?></p><?php endif; ?>
<?php if($user['age']): ?><p><strong>سن:</strong> <?= (int)$user['age'] ?></p><?php endif; ?>
<?php if($user['city']): ?><p><strong>شهر:</strong> <?= htmlspecialchars($user['city']) ?></p><?php endif; ?>
<?php if($user['resume']): ?><p><strong>رزومه:</strong> <?= nl2br(htmlspecialchars($user['resume'])) ?></p><?php endif; ?>
</div>

<details class="community-management" id="join-community" <?= isset($_GET['join_community']) ? 'open' : '' ?>>
<summary>➕ عضویت در جامعه</summary>

<!-- عضویت در جوامع موجود -->
<div class="box">
<h3>عضویت در جامعه‌های موجود</h3>
<form action="join_community.php" method="post">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($community_duty_csrf, ENT_QUOTES, 'UTF-8') ?>">
<?php
$sq=$conn->prepare("
SELECT c.id, c.name, c.parent_community_id, p.name AS parent_name
FROM communities c
LEFT JOIN communities p ON p.id = c.parent_community_id
WHERE c.id NOT IN (SELECT community_id FROM community_members WHERE user_id=?)
ORDER BY COALESCE(p.name, c.name), (c.parent_community_id IS NOT NULL), c.name
");
$sq->bind_param("i",$user_id);
$sq->execute();
$new_comms=$sq->get_result();
$sq->close();
?>
<select name="community_id" id="joinCommunitySelect" required class="community-select-native">
<option value="">— انتخاب جامعه —</option>
<?php while($nc=$new_comms->fetch_assoc()): ?>
<option value="<?= (int)$nc['id'] ?>" <?= isset($_GET['join_community']) && (int)$_GET['join_community'] === (int)$nc['id'] ? 'selected' : '' ?>><?= htmlspecialchars($nc['name']) ?></option>
<?php endwhile; ?>
</select>
<div class="community-picker" id="communityPicker">
<button type="button" class="community-picker-toggle" id="communityPickerToggle">— انتخاب جامعه — <span>▾</span></button>
<div class="community-picker-list" id="communityPickerList" hidden>
<?php
$new_comms->data_seek(0);
while($nc=$new_comms->fetch_assoc()):
$is_child = !empty($nc['parent_community_id']);
?>
<button type="button" class="community-picker-option <?= $is_child ? 'child-community' : 'independent-community' ?>" data-value="<?= (int)$nc['id'] ?>">
<span class="community-name">□ <?= htmlspecialchars($nc['name']) ?></span>
<span class="community-kind"><?= $is_child ? 'زیرمجموعهٔ ' . htmlspecialchars($nc['parent_name']) : 'جامعهٔ مستقل' ?></span>
</button>
<?php endwhile; ?>
</div>
</div>
<button type="submit">عضویت</button>
</form>
</div>

</details>

<div style="text-align:center;margin-top:20px;">
<?php if (isset($_GET['devices_revoked'])): ?>
<p style="color:#176b3a;">دسترسی دستگاه‌های به‌خاطرسپرده‌شده لغو شد.</p>
<?php endif; ?>
<form method="post" action="manage_remembered_devices.php" style="margin:12px auto;max-width:420px;" onsubmit="return confirm('ورود خودکار در همه دستگاه‌های به‌خاطرسپرده‌شده لغو شود؟');">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($remember_devices_csrf, ENT_QUOTES, 'UTF-8') ?>">
<button type="submit" style="background:#8a3d3d;color:#fff;padding:9px 14px;border:0;border-radius:7px;">لغو به‌خاطرسپاری همه دستگاه‌ها</button>
</form>
<p style="font-size:12px;color:#667085;">این گزینه ورود خودکار دستگاه‌ها را لغو می‌کند؛ نشست‌هایی که هم‌اکنون باز هستند تا زمان خروج یا پایان نشست فعال می‌مانند.</p>
<form method="post" action="switch_account.php" style="margin:12px auto;max-width:420px;" onsubmit="return confirm('از حساب فعلی خارج شوید و با حساب دیگری وارد شوید؟');">
<input type="hidden" name="csrf_token" value="<?= htmlspecialchars($remember_devices_csrf, ENT_QUOTES, 'UTF-8') ?>">
<button type="submit" style="background:#1769aa;color:#fff;padding:10px 14px;border:0;border-radius:7px;width:100%;">ورود با حساب دیگر</button>
</form>
<a href="logout.php">🚪 خروج از حساب</a>
</div>

</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const menu = document.querySelector('.profile-quick-menu-items');
    if (!menu) return;

    // بخش جوامع از منوی سه‌خط جدا و در ابتدای محتوای پروفایل قرار می‌گیرد.
    const communitiesMenu = document.getElementById('profile-communities-menu');
    const profileHeader = document.querySelector('.profile-header');
    if (communitiesMenu && profileHeader) {
        communitiesMenu.classList.add('profile-communities-page');
        profileHeader.insertAdjacentElement('afterend', communitiesMenu);
    }

    const communitiesContent = communitiesMenu && communitiesMenu.querySelector('.profile-communities-menu-content');
    const joinSection = document.getElementById('join-community');
    if (communitiesContent && joinSection) {
        const createLink = communitiesContent.querySelector('.community-create-link');
        if (createLink) createLink.insertAdjacentElement('afterend', joinSection);
        else communitiesContent.appendChild(joinSection);
    }
});
</script>
</body>
</html>