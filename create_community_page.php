<?php
session_start();
include "db.php";
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}
if (empty($_SESSION['community_hierarchy_csrf'])) {
    $_SESSION['community_hierarchy_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['community_hierarchy_csrf'];

// فهرست عمومی جامعه‌ها برای پیشنهاد موارد نزدیک هنگام ایجاد جامعه
$similarity_communities = [];
$similarity_result = $conn->query("SELECT id, name, approach, community_type FROM communities ORDER BY name");
if ($similarity_result) {
    while ($similarity_row = $similarity_result->fetch_assoc()) {
        $similarity_communities[] = [
            'id' => (int)$similarity_row['id'],
            'name' => (string)$similarity_row['name'],
            'approach' => (string)$similarity_row['approach'],
            'type' => (string)$similarity_row['community_type']
        ];
    }
    $similarity_result->free();
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ایجاد جامعه | دولت عشق</title>
<!-- صفحه مستقل ایجاد جامعه -->
<style>
body{font-family:tahoma,sans-serif;background:#eef3f8;margin:0;padding:16px;color:#243447}
.container{max-width:760px;margin:0 auto}
.box{background:#fff;border:1px solid #d5deea;border-radius:12px;padding:18px;margin:14px 0;box-shadow:0 2px 8px rgba(25,45,70,.05)}
h2{margin-top:0;color:#1d4268}
.guidance{background:#f1f7f4;border:1px solid #b9d8c8;border-right:4px solid #25845a;border-radius:10px;padding:14px 16px;margin:12px 0 18px;line-height:2;color:#23372d}
label{display:block;font-weight:bold;margin:14px 0 5px}
input,select,textarea,button{width:100%;box-sizing:border-box;padding:12px;border:1px solid #b8c3d1;border-radius:7px;font:16px tahoma,sans-serif;margin-top:6px}
textarea{min-height:130px;line-height:1.9}
button{border:0;background:#2065d1;color:#fff;font-weight:bold;cursor:pointer;margin-top:18px}
.back{display:inline-block;color:#2065d1;text-decoration:none;font-weight:bold;margin-bottom:8px}
.note{line-height:1.9}
</style>
</head>
<body>
<div class="container">
<div class="box">
<a class="back" href="profile.php">← بازگشت به پروفایل</a>
<h2>➕ ایجاد جامعه جدید</h2>
<div class="guidance">
<strong style="display:block;font-size:16px;margin-bottom:8px;">پیش از ایجاد جامعه، لطفاً این اصول را بخوانید</strong>
<p>در دولت عشق دو نوع جامعه می‌تواند شکل بگیرد و تشخیص تفاوت آن‌ها هنگام ایجاد جامعه اهمیت دارد:</p>
<p><strong>۱. جامعه‌های متناظر با جامعه‌های واقعی:</strong> مانند کشور، شهر، روستا، محله، محل کار، دانشگاه یا یک سازمان مشخص. برای هر جامعه واقعی باید فقط یک جامعه رسمی و متناظر در سامانه وجود داشته باشد. بنابراین پیش از ایجاد چنین جامعه‌ای، بررسی کنید که جامعه‌ای با همان هویت و محدوده قبلاً ایجاد نشده باشد. ایجاد جامعه موازی برای همان کشور، شهر یا اجتماع، صرفاً به دلیل اختلاف‌نظر، نارضایتی از مدیران یا نتیجه یک رأی‌گیری، با اصل یگانگی جامعه سازگار نیست.</p>
<p><strong>۲. جامعه‌های مستقلِ دیجیتال:</strong> مانند انجمن علمی، گروه پژوهشی، جامعه دانش‌محور یا جمعی با هدف علمی، فرهنگی، هنری و تخصصی مشترک. برای ایجاد این نوع جامعه لازم نیست اجتماع مشابهی از قبل در جهان بیرون وجود داشته باشد؛ افراد می‌توانند در خود دولت عشق با هدف و موضوعی روشن گرد هم آیند.</p>
<p><strong>نکته مهم:</strong> تشکیل جامعه مستقل دیجیتال آزاد است، اما نباید آن را به‌عنوان جامعه رسمی موازیِ یک جامعه واقعی موجود معرفی کرد. برای مثال، می‌توان یک انجمن علمی درباره ایران ایجاد کرد، اما ایجاد جامعه‌ای دیگر با ادعای نمایندگی رسمی همان کشور، صرفاً به دلیل اختلاف با جامعه رسمی آن، با اصل یگانگی جامعه‌های واقعی سازگار نیست.</p>
<p>جامعه متعلق به سازنده یا مدیر آن نیست. اعضای واجد شرایط باید فرصت عادلانه عضویت، بیان دیدگاه، ارائه پیشنهاد، مشارکت در تصمیم‌گیری و نظارت داشته باشند. اختلاف‌ها نیز باید تا حد امکان در همان بستر مشترک و از راه گفت‌وگو، پیشنهاد، رأی‌گیری و اصلاح مدیریت پیگیری شوند.</p>
<p style="margin-bottom:0"><strong>لطفاً هنگام انتخاب «نوع جامعه» و نوشتن «وظایف و رویکردها»، روشن کنید جامعه‌ای که ایجاد می‌کنید متناظر با کدام اجتماع واقعی است یا با چه موضوع و هدف مستقلی در فضای دیجیتال شکل می‌گیرد.</strong></p>
</div>
<form action="create_community.php" method="post">
<input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
<label for="community_name">نام جامعه*</label>
<input id="community_name" type="text" name="community_name" required>
<div id="similarCommunitySuggestions" style="display:none;margin:8px 0;padding:12px;border:1px solid #c9d9eb;border-radius:8px;background:#f5f9ff;line-height:1.9">
<strong style="display:block;margin-bottom:6px">جامعه‌های نزدیک به موضوع شما</strong>
<p style="font-size:12px;color:#596579;margin:0 0 7px">این پیشنهادها فقط برای آگاهی و انتخاب سنجیده‌تر هستند و مانع ایجاد جامعه مستقل نمی‌شوند.</p>
<div id="similarCommunityList"></div>
</div>
<label for="communityType">نوع جامعه*</label>
<select name="community_type" id="communityType" required>
<option value="کشور">کشور</option>
<option value="شهر">شهر</option>
<option value="روستا یا منطقه">روستا یا منطقه</option>
<option value="کارخانه یا محل کار">کارخانه یا محل کار</option>
<option value="دانشگاه یا مرکز آموزشی">دانشگاه یا مرکز آموزشی</option>
<option value="سازمان یا نهاد">سازمان یا نهاد</option>
<option value="گروه با هدف مشترک" selected>گروه با هدف مشترک</option>
<option value="سایر">سایر</option>
</select>
<input type="text" name="community_type_custom" id="communityTypeCustom" maxlength="100" placeholder="نوع جامعه را بنویسید" style="display:none">
<label for="community_approach">وظایف و رویکردها*</label>
<textarea id="community_approach" name="community_approach" required></textarea>
<label style="font-weight:normal"><input type="checkbox" name="join_now" value="1" style="width:auto"> همین الان عضو شوم</label>
<button type="submit">✅ ایجاد جامعه</button>
</form>
</div>
</div>
<script>
(function(){
 const communities = <?= json_encode($similarity_communities, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
 const nameInput = document.getElementById('community_name');
 const approachInput = document.getElementById('community_approach');
 const suggestionBox = document.getElementById('similarCommunitySuggestions');
 const suggestionList = document.getElementById('similarCommunityList');
 function normalizeText(value){
  return String(value || '').toLowerCase().replace(/[يى]/g,'ی').replace(/ك/g,'ک')
   .replace(/[\u200c\u200d]/g,' ').replace(/[^\p{L}\p{N}\s]/gu,' ').replace(/\s+/g,' ').trim();
 }
 function tokens(value){return normalizeText(value).split(' ').filter(word=>word.length>2);}
 function score(inputTokens,candidateTokens){
  if(!inputTokens.length||!candidateTokens.length)return 0;
  const candidateSet=new Set(candidateTokens);
  const uniqueInput=new Set(inputTokens);
  let matches=0;
  uniqueInput.forEach(word=>{if(candidateSet.has(word))matches++;});
  return matches/uniqueInput.size;
 }
 function updateSimilarCommunities(){
  if(!nameInput||!approachInput||!suggestionBox||!suggestionList)return;
  const nameTokens=tokens(nameInput.value);
  const approachTokens=tokens(approachInput.value);
  if(!nameTokens.length&&!approachTokens.length){suggestionBox.style.display='none';return;}
  const normalizedName=normalizeText(nameInput.value);
  const ranked=communities.map(item=>{
   const exactName=normalizedName!==''&&normalizedName===normalizeText(item.name);
   const nameScore=score(nameTokens,tokens(item.name));
   const approachScore=score(approachTokens,tokens(item.approach));
   return {item,exactName,score:exactName?1:(nameScore*0.65)+(approachScore*0.35)};
  }).filter(row=>row.score>=0.12)
    .sort((a,b)=>Number(b.exactName)-Number(a.exactName)||b.score-a.score)
    .slice(0,5);
  suggestionList.textContent='';
  if(!ranked.length){suggestionBox.style.display='none';return;}
  ranked.forEach(row=>{
   const wrapper=document.createElement('div');
   const link=document.createElement('a');
   link.href='search.php?q='+encodeURIComponent(row.item.name);
   link.textContent=row.item.name;
   link.style.cssText='display:block;padding:7px 0;border-top:1px solid #e2eaf3';
   const detail=document.createElement('div');
   detail.textContent=row.item.type||'جامعه موجود';
   detail.style.cssText='font-size:11px;color:#667085;font-weight:normal';
   wrapper.appendChild(link);
   wrapper.appendChild(detail);
   suggestionList.appendChild(wrapper);
  });
  suggestionBox.style.display='block';
 }
 if(nameInput&&approachInput){
  nameInput.addEventListener('input',updateSimilarCommunities);
  approachInput.addEventListener('input',updateSimilarCommunities);
 }
 const typeSelect=document.getElementById('communityType');
 const customType=document.getElementById('communityTypeCustom');
 function updateCustomType(){
  const other=typeSelect.value==='سایر';
  customType.style.display=other?'block':'none';
  customType.required=other;
  if(!other) customType.value='';
 }
 typeSelect.addEventListener('change',updateCustomType);
 updateCustomType();
})();
</script>
</body>
</html>