// Grocery App - Frontend Logic (jQuery 3.x)

const API       = '/api';
// Hybrid Android distribution: direct APK download now; swap to Google Play URL when live.
const ANDROID_APP_URL = '/downloads/SharedCart.apk';
const ANDROID_APP_NOTICE_KEY = 'sharedcart_android_app_launch_v1_seen';

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js?v=20261215-conversion-i18n-2').catch(() => {});
    });
}
const POLL_MS   = 5000;
const KITCHEN_CAPTURE_MAX_DIMENSION = 1280;
const KITCHEN_CAPTURE_QUALITY = .76;


const TABLER_SPRITE_URL = '/img/tabler-icons.svg?v=20261215-conversion-i18n-2';
const KITCHEN_AREAS = [
    { code: 'fridge_inside' },
    { code: 'fridge_door' },
    { code: 'vegetable_drawers' },
    { code: 'freezer' },
    { code: 'pantry' }
];
const KITCHEN_MAX_PHOTOS = 3;
let pendingKitchenArea = null;
let pendingKitchenSlot = null;
let imagePreviewGallery = [];
let imagePreviewIndex = 0;

function tablerIcon(name, className = 'tabler-icon') {
    const safeName = String(name || '').replace(/[^a-z0-9-]/gi, '');
    const safeClassName = String(className || 'tabler-icon').replace(/[^a-z0-9 _-]/gi, '');
    return $(`<svg class="icon icon-tabler icon-tabler-${safeName} ${safeClassName}" aria-hidden="true" focusable="false"><use href="${TABLER_SPRITE_URL}#tabler-${safeName}"></use></svg>`);
}

function renderNewItemImageButton(hasImage) {
    const $button = $('#btnPickItemImage').empty();
    $button.append(tablerIcon('photo'));
    if (hasImage) {
        $button.append(tablerIcon('check', 'tabler-icon image-picker-check'));
    }
    $button.toggleClass('has-image', !!hasImage)
        .attr('aria-label', hasImage ? uiText('message001') : uiText('message002'));
    const $thumbWrap = $('#newItemThumbWrap');
    const $thumbImg = $('#newItemThumbImg');
    if ($thumbWrap.length && $thumbImg.length) {
        const prevUrl = $thumbImg.data('objectUrl');
        if (prevUrl) {
            URL.revokeObjectURL(prevUrl);
            $thumbImg.removeData('objectUrl');
        }
        if (hasImage && pendingNewItemImage) {
            const url = URL.createObjectURL(pendingNewItemImage);
            $thumbImg.attr('src', url).data('objectUrl', url);
            $thumbWrap.removeClass('hidden');
        } else {
            $thumbImg.attr('src', '');
            $thumbWrap.addClass('hidden');
        }
    }
}

const SUPPORTED_LANGUAGE_CODES = ['he', 'en', 'zh', 'hi', 'es', 'fr', 'ar', 'bn', 'pt', 'ru', 'ur'];
// Keep conversion copy with its menu code so older language bundles cannot fall back to English.
const ITEM_TYPE_COPY = {
    "he": {
        "item_make_staple": "הפוך למוצר ברזל",
        "item_make_regular": "הפוך למוצר רגיל",
        "item_type_confirm": "לשנות את סוג המוצר? הסימון כנלקח יתאפס."
    },
    "en": {
        "item_make_staple": "Make staple item",
        "item_make_regular": "Make regular item",
        "item_type_confirm": "Change this item’s type? Its completed mark will be cleared."
    },
    "zh": {
        "item_make_staple": "设为常备商品",
        "item_make_regular": "设为普通商品",
        "item_type_confirm": "更改商品类型？已完成标记将被清除。"
    },
    "hi": {
        "item_make_staple": "नियमित ज़रूरत का उत्पाद बनाएं",
        "item_make_regular": "सामान्य उत्पाद बनाएं",
        "item_type_confirm": "उत्पाद का प्रकार बदलें? पूरा होने का निशान हट जाएगा।"
    },
    "es": {
        "item_make_staple": "Convertir en producto básico",
        "item_make_regular": "Convertir en producto normal",
        "item_type_confirm": "¿Cambiar el tipo de producto? Se quitará la marca de completado."
    },
    "fr": {
        "item_make_staple": "Transformer en produit de base",
        "item_make_regular": "Transformer en produit ordinaire",
        "item_type_confirm": "Changer le type de produit ? La coche sera effacée."
    },
    "ar": {
        "item_make_staple": "تحويل إلى منتج أساسي",
        "item_make_regular": "تحويل إلى منتج عادي",
        "item_type_confirm": "هل تريد تغيير نوع المنتج؟ سيتم مسح علامة الاكتمال."
    },
    "bn": {
        "item_make_staple": "নিত্যপ্রয়োজনীয় পণ্য করুন",
        "item_make_regular": "সাধারণ পণ্য করুন",
        "item_type_confirm": "পণ্যের ধরন পরিবর্তন করবেন? সম্পন্ন চিহ্ন মুছে যাবে।"
    },
    "pt": {
        "item_make_staple": "Tornar produto básico",
        "item_make_regular": "Tornar produto comum",
        "item_type_confirm": "Alterar o tipo do produto? A marca de concluído será removida."
    },
    "ru": {
        "item_make_staple": "Сделать постоянным товаром",
        "item_make_regular": "Сделать обычным товаром",
        "item_type_confirm": "Изменить тип товара? Отметка о покупке будет снята."
    },
    "ur": {
        "item_make_staple": "بنیادی ضرورت کی چیز بنائیں",
        "item_make_regular": "عام چیز بنائیں",
        "item_type_confirm": "چیز کی قسم تبدیل کریں؟ مکمل ہونے کا نشان ہٹا دیا جائے گا۔"
    }
};

function itemTypeText(key) {
    const copy = ITEM_TYPE_COPY[normalizeLanguage(currentLanguage)] || ITEM_TYPE_COPY.en;
    return copy[key] || ITEM_TYPE_COPY.en[key] || key;
}

const LANGUAGE_BUNDLE_VERSION = '20261126-4';
const LANGUAGE_STORAGE_KEY = 'sharedcart_language';
const LANGUAGE_PENDING_KEY = 'sharedcart_language_pending';
const SHARED_CART_FRONTEND_VERSION = '20261213-profile-1';
const APP_UPDATE_NOTICE_KEY = 'sharedcart_update_notice_seen_1';
const RECIPE_ANNOUNCEMENT_KEY = 'sharedcart_recipe_import_launch_v1_seen';
const BROWSER_NOTIFICATION_NOTICE_KEY = 'sharedcart_browser_notification_notice_20261204_1';
const BROWSER_NOTIFICATION_COPY = {
    he: {
        title: 'התראות דפדפן',
        description: 'קבלו התראה כשמשתתף אחר לוקח פריט שהוספתם.',
        enable: 'הפעלת התראות בדפדפן',
        enabled: 'התראות דפדפן פעילות.',
        default: 'הפעילו התראות כדי לקבל עדכון כשמישהו אחר לוקח פריט שהוספתם.',
        denied: 'ההתראות חסומות ב-Chrome. פתחו את הגדרות האתר ואפשרו התראות.',
        deniedHelpIos: 'באייפון: פתחו הגדרות › התראות › SharedCart (או Safari), ואפשרו התראות.',
        deniedHelpAndroid: 'ב-Android: פתחו את הגדרות האתר ב-Chrome ואפשרו התראות עבור SharedCart.',
        deniedHelpDesktop: 'פתחו את הגדרות האתר בדפדפן ואפשרו התראות עבור SharedCart.',
        unsupported: 'הדפדפן הזה אינו תומך בהתראות.',
        failed: 'לא ניתן היה להפעיל התראות כרגע. נסו שוב מאוחר יותר.'
    },
    en: {
        title: 'Browser notifications',
        description: 'Receive an alert when another member takes an item you added.',
        enable: 'Enable browser notifications',
        enabled: 'Browser notifications are enabled.',
        default: 'Enable notifications to receive an alert when another member takes an item you added.',
        denied: 'Notifications are blocked in your browser. Open site settings and allow notifications.',
        deniedHelpIos: 'On iPhone: open Settings › Notifications › SharedCart (or Safari) and allow notifications.',
        deniedHelpAndroid: 'On Android: open the site settings in Chrome and allow notifications for SharedCart.',
        deniedHelpDesktop: 'Open your browser site settings and allow notifications for SharedCart.',
        unsupported: 'This browser does not support notifications.',
        failed: 'Notifications could not be enabled right now. Please try again later.'
    },
    zh: {
        title: '浏览器通知',
        description: '当其他成员拿走您添加的商品时收到提醒。',
        enable: '启用浏览器通知',
        enabled: '浏览器通知已启用。',
        default: '启用通知，当他人拿走您添加的商品时收到提醒。',
        denied: '浏览器已阻止通知。请打开网站设置并允许通知。',
        deniedHelpIos: '在 iPhone 上：打开设置 › 通知 › SharedCart（或 Safari）并允许通知。',
        deniedHelpAndroid: '在 Android 上：在 Chrome 中打开网站设置并允许 SharedCart 发送通知。',
        deniedHelpDesktop: '请打开浏览器网站设置并允许 SharedCart 发送通知。',
        unsupported: '此浏览器不支持通知。',
        failed: '目前无法启用通知，请稍后重试。'
    },
    hi: {
        title: 'ब्राउज़र सूचनाएँ',
        description: 'जब कोई अन्य सदस्य आपके जोड़े गए आइटम को ले, तो अलर्ट पाएँ।',
        enable: 'ब्राउज़र सूचनाएँ सक्षम करें',
        enabled: 'ब्राउज़र सूचनाएँ सक्षम हैं।',
        default: 'जब कोई अन्य सदस्य आपका आइटम ले तो अलर्ट पाने के लिए सूचनाएँ सक्षम करें।',
        denied: 'ब्राउज़र में सूचनाएँ ब्लॉक हैं। साइट सेटिंग्स खोलें और सूचनाएँ अनुमति दें।',
        deniedHelpIos: 'iPhone पर: Settings › Notifications › SharedCart (या Safari) खोलें और सूचनाएँ अनुमति दें।',
        deniedHelpAndroid: 'Android पर: Chrome में साइट सेटिंग्स खोलें और SharedCart के लिए सूचनाएँ अनुमति दें।',
        deniedHelpDesktop: 'ब्राउज़र की साइट सेटिंग्स खोलें और SharedCart के लिए सूचनाएँ अनुमति दें।',
        unsupported: 'यह ब्राउज़र सूचनाओं का समर्थन नहीं करता।',
        failed: 'अभी सूचनाएँ सक्षम नहीं की जा सकीं। कृपया बाद में प्रयास करें।'
    },
    es: {
        title: 'Notificaciones del navegador',
        description: 'Recibe una alerta cuando otro miembro tome un artículo que añadiste.',
        enable: 'Activar notificaciones del navegador',
        enabled: 'Las notificaciones del navegador están activadas.',
        default: 'Activa las notificaciones para recibir una alerta cuando alguien tome un artículo que añadiste.',
        denied: 'Las notificaciones están bloqueadas en el navegador. Abre la configuración del sitio y permítelas.',
        deniedHelpIos: 'En iPhone: abre Ajustes › Notificaciones › SharedCart (o Safari) y permite las notificaciones.',
        deniedHelpAndroid: 'En Android: abre la configuración del sitio en Chrome y permite las notificaciones de SharedCart.',
        deniedHelpDesktop: 'Abre la configuración del sitio en tu navegador y permite las notificaciones de SharedCart.',
        unsupported: 'Este navegador no admite notificaciones.',
        failed: 'No se pudieron activar las notificaciones ahora. Inténtalo más tarde.'
    },
    fr: {
        title: 'Notifications du navigateur',
        description: 'Recevez une alerte lorsqu’un autre membre prend un article que vous avez ajouté.',
        enable: 'Activer les notifications du navigateur',
        enabled: 'Les notifications du navigateur sont activées.',
        default: 'Activez les notifications pour être alerté lorsqu’un membre prend un article que vous avez ajouté.',
        denied: 'Les notifications sont bloquées dans le navigateur. Ouvrez les paramètres du site pour les autoriser.',
        deniedHelpIos: 'Sur iPhone : ouvrez Réglages › Notifications › SharedCart (ou Safari) et autorisez les notifications.',
        deniedHelpAndroid: 'Sur Android : ouvrez les paramètres du site dans Chrome et autorisez les notifications pour SharedCart.',
        deniedHelpDesktop: 'Ouvrez les paramètres du site dans votre navigateur et autorisez les notifications pour SharedCart.',
        unsupported: 'Ce navigateur ne prend pas en charge les notifications.',
        failed: 'Impossible d’activer les notifications pour le moment. Veuillez réessayer plus tard.'
    },
    ar: {
        title: 'إشعارات المتصفح',
        description: 'احصل على تنبيه عندما يأخذ عضو آخر عنصرًا أضفته.',
        enable: 'تفعيل إشعارات المتصفح',
        enabled: 'إشعارات المتصفح مفعّلة.',
        default: 'فعّل الإشعارات لتلقي تنبيه عندما يأخذ شخص آخر عنصرًا أضفته.',
        denied: 'الإشعارات محظورة في المتصفح. افتح إعدادات الموقع واسمح بالإشعارات.',
        deniedHelpIos: 'على iPhone: افتح الإعدادات › الإشعارات › SharedCart (أو Safari) واسمح بالإشعارات.',
        deniedHelpAndroid: 'على Android: افتح إعدادات الموقع في Chrome واسمح بالإشعارات لـ SharedCart.',
        deniedHelpDesktop: 'افتح إعدادات الموقع في المتصفح واسمح بالإشعارات لـ SharedCart.',
        unsupported: 'هذا المتصفح لا يدعم الإشعارات.',
        failed: 'تعذر تفعيل الإشعارات الآن. يرجى المحاولة لاحقًا.'
    },
    bn: {
        title: 'ব্রাউজার বিজ্ঞপ্তি',
        description: 'অন্য সদস্য আপনার যোগ করা আইটেম নিলে সতর্কতা পান।',
        enable: 'ব্রাউজার বিজ্ঞপ্তি চালু করুন',
        enabled: 'ব্রাউজার বিজ্ঞপ্তি চালু আছে।',
        default: 'অন্য কেউ আপনার যোগ করা আইটেম নিলে সতর্কতা পেতে বিজ্ঞপ্তি চালু করুন।',
        denied: 'ব্রাউজারে বিজ্ঞপ্তি ব্লক করা আছে। সাইট সেটিংস খুলে বিজ্ঞপ্তির অনুমতি দিন।',
        deniedHelpIos: 'iPhone-এ: Settings › Notifications › SharedCart (অথবা Safari) খুলে বিজ্ঞপ্তির অনুমতি দিন।',
        deniedHelpAndroid: 'Android-এ: Chrome-এ সাইট সেটিংস খুলে SharedCart-এর জন্য বিজ্ঞপ্তির অনুমতি দিন।',
        deniedHelpDesktop: 'ব্রাউজারের সাইট সেটিংস খুলে SharedCart-এর জন্য বিজ্ঞপ্তির অনুমতি দিন।',
        unsupported: 'এই ব্রাউজার বিজ্ঞপ্তি সমর্থন করে না।',
        failed: 'এই মুহূর্তে বিজ্ঞপ্তি চালু করা যায়নি। পরে আবার চেষ্টা করুন।'
    },
    pt: {
        title: 'Notificações do navegador',
        description: 'Receba um alerta quando outro membro pegar um item que você adicionou.',
        enable: 'Ativar notificações do navegador',
        enabled: 'As notificações do navegador estão ativadas.',
        default: 'Ative as notificações para receber um alerta quando alguém pegar um item que você adicionou.',
        denied: 'As notificações estão bloqueadas no navegador. Abra as configurações do site e permita notificações.',
        deniedHelpIos: 'No iPhone: abra Ajustes › Notificações › SharedCart (ou Safari) e permita as notificações.',
        deniedHelpAndroid: 'No Android: abra as configurações do site no Chrome e permita notificações para o SharedCart.',
        deniedHelpDesktop: 'Abra as configurações do site no navegador e permita notificações para o SharedCart.',
        unsupported: 'Este navegador não suporta notificações.',
        failed: 'Não foi possível ativar as notificações agora. Tente novamente mais tarde.'
    },
    ru: {
        title: 'Уведомления браузера',
        description: 'Получайте уведомление, когда другой участник берёт добавленный вами товар.',
        enable: 'Включить уведомления браузера',
        enabled: 'Уведомления браузера включены.',
        default: 'Включите уведомления, чтобы узнавать, когда кто-то берёт добавленный вами товар.',
        denied: 'Уведомления заблокированы в браузере. Откройте настройки сайта и разрешите уведомления.',
        deniedHelpIos: 'На iPhone: откройте Настройки › Уведомления › SharedCart (или Safari) и разрешите уведомления.',
        deniedHelpAndroid: 'На Android: откройте настройки сайта в Chrome и разрешите уведомления для SharedCart.',
        deniedHelpDesktop: 'Откройте настройки сайта в браузере и разрешите уведомления для SharedCart.',
        unsupported: 'Этот браузер не поддерживает уведомления.',
        failed: 'Не удалось включить уведомления сейчас. Попробуйте позже.'
    },
    ur: {
        title: 'براؤزر اطلاعات',
        description: 'جب کوئی اور رکن آپ کا شامل کردہ آئٹم لے تو الرٹ حاصل کریں۔',
        enable: 'براؤزر اطلاعات فعال کریں',
        enabled: 'براؤزر اطلاعات فعال ہیں۔',
        default: 'جب کوئی اور آپ کا شامل کردہ آئٹم لے تو الرٹ پانے کے لیے اطلاعات فعال کریں۔',
        denied: 'براؤزر میں اطلاعات بلاک ہیں۔ سائٹ کی ترتیبات کھولیں اور اطلاعات کی اجازت دیں۔',
        deniedHelpIos: 'iPhone پر: Settings › Notifications › SharedCart (یا Safari) کھولیں اور اطلاعات کی اجازت دیں۔',
        deniedHelpAndroid: 'Android پر: Chrome میں سائٹ کی ترتیبات کھولیں اور SharedCart کے لیے اطلاعات کی اجازت دیں۔',
        deniedHelpDesktop: 'براؤزر کی سائٹ ترتیبات کھولیں اور SharedCart کے لیے اطلاعات کی اجازت دیں۔',
        unsupported: 'یہ براؤزر اطلاعات کی سہولت نہیں دیتا۔',
        failed: 'اس وقت اطلاعات فعال نہیں کی جا سکیں۔ براہِ کرم بعد میں دوبارہ کوشش کریں۔'
    }
};
const BROWSER_NOTIFICATION_NOTICE_COPY = {
    he: { title: 'רוצים לקבל עדכונים?', description: 'הפעילו התראות בדפדפן כדי לקבל עדכון כשמישהו לוקח פריט שהוספתם.', open: 'להפעלת התראות', dismiss: 'אולי אחר כך', close: 'סגור הודעה' },
    en: { title: 'Want to receive updates?', description: 'Enable browser notifications to receive an alert when another member takes an item you added.', open: 'Enable notifications', dismiss: 'Maybe later', close: 'Close notice' },
    zh: { title: '想接收更新提醒吗？', description: '启用浏览器通知，当其他成员拿走您添加的商品时收到提醒。', open: '启用通知', dismiss: '以后再说', close: '关闭通知' },
    hi: { title: 'अपडेट पाना चाहते हैं?', description: 'जब कोई अन्य सदस्य आपके जोड़े गए आइटम को ले, तो अलर्ट पाने के लिए ब्राउज़र सूचनाएँ सक्षम करें।', open: 'सूचनाएँ सक्षम करें', dismiss: 'शायद बाद में', close: 'सूचना बंद करें' },
    es: { title: '¿Quieres recibir avisos?', description: 'Activa las notificaciones del navegador para saber cuándo otro miembro toma un artículo que añadiste.', open: 'Activar notificaciones', dismiss: 'Quizás más tarde', close: 'Cerrar aviso' },
    fr: { title: 'Recevoir des mises à jour ?', description: 'Activez les notifications du navigateur pour être averti lorsqu’un membre prend un article que vous avez ajouté.', open: 'Activer les notifications', dismiss: 'Peut-être plus tard', close: 'Fermer l’avis' },
    ar: { title: 'هل تريد تلقي التحديثات؟', description: 'فعّل إشعارات المتصفح لتلقي تنبيه عندما يأخذ شخص آخر عنصرًا أضفته.', open: 'تفعيل الإشعارات', dismiss: 'ربما لاحقًا', close: 'إغلاق الإشعار' },
    bn: { title: 'আপডেট পেতে চান?', description: 'অন্য সদস্য আপনার যোগ করা আইটেম নিলে সতর্কতা পেতে ব্রাউজার বিজ্ঞপ্তি চালু করুন।', open: 'বিজ্ঞপ্তি চালু করুন', dismiss: 'হয়তো পরে', close: 'বিজ্ঞপ্তি বন্ধ করুন' },
    pt: { title: 'Quer receber atualizações?', description: 'Ative as notificações do navegador para receber um alerta quando alguém pegar um item que você adicionou.', open: 'Ativar notificações', dismiss: 'Talvez depois', close: 'Fechar aviso' },
    ru: { title: 'Хотите получать обновления?', description: 'Включите уведомления браузера, чтобы получать оповещение, когда другой участник берёт ваш товар.', open: 'Включить уведомления', dismiss: 'Может быть, позже', close: 'Закрыть уведомление' },
    ur: { title: 'اپ ڈیٹس حاصل کرنا چاہتے ہیں؟', description: 'جب کوئی اور آپ کا شامل کردہ آئٹم لے تو الرٹ پانے کے لیے براؤزر اطلاعات فعال کریں۔', open: 'اطلاعات فعال کریں', dismiss: 'شاید بعد میں', close: 'نوٹس بند کریں' }
};
const APP_UPDATE_NOTICE_COPY = {
    he: { title: 'נדרש עדכון ל־SharedCart', description: 'כדי שהאפליקציה תעבוד כראוי, יש לעדכן אותה. לחצו על הכפתור כדי ש‑Chrome יציע את ההתקנה.', button: 'עדכון / התקנת האפליקציה', close: 'סגור הודעת עדכון', fallback: 'Chrome לא הציע התקנה אוטומטית. פתחו את תפריט Chrome (⋮) ובחרו "התקנת אפליקציה" או "הוספה למסך הבית".' },
    en: { title: 'SharedCart update available', description: 'Install or update the SharedCart app for the best experience. Tap the button below to prompt installation.', button: 'Update / Install app', close: 'Close update notice', fallback: 'Chrome did not offer an automatic install prompt. Open the Chrome ⋮ menu and choose “Install app” or “Add to Home screen”. If neither option appears, remove the existing SharedCart app and open sharedcart.h1la.com directly in Chrome.' },
    zh: { title: 'SharedCart 有可用更新', description: '为获得最佳体验，请安装或更新 SharedCart 应用。点击下方按钮以提示安装。', button: '更新 / 安装应用', close: '关闭更新提示', fallback: '浏览器未自动弹出安装提示。请打开浏览器菜单并选择“安装应用”或“添加到主屏幕”。' },
    hi: { title: 'SharedCart अपडेट उपलब्ध है', description: 'बेहतर अनुभव के लिए SharedCart ऐप इंस्टॉल या अपडेट करें। इंस्टॉल करने के लिए नीचे बटन दबाएँ।', button: 'ऐप अपडेट / इंस्टॉल करें', close: 'अपडेट सूचना बंद करें', fallback: 'ब्राउज़र ने स्वचालित इंस्टॉल प्रॉम्प्ट नहीं दिखाया। Chrome के ⋮ मेनू में “Install app” या “Add to Home screen” चुनें।' },
    es: { title: 'Actualización de SharedCart disponible', description: 'Instala o actualiza la app de SharedCart para la mejor experiencia. Pulsa el botón para iniciar la instalación.', button: 'Actualizar / Instalar app', close: 'Cerrar aviso de actualización', fallback: 'El navegador no mostró el aviso automático. Abre el menú ⋮ de Chrome y elige “Instalar app” o “Añadir a la pantalla de inicio”.' },
    fr: { title: 'Mise à jour de SharedCart disponible', description: 'Installez ou mettez à jour l’application SharedCart pour une meilleure expérience. Appuyez sur le bouton ci-dessous.', button: 'Mettre à jour / Installer', close: 'Fermer l’avis de mise à jour', fallback: 'Le navigateur n’a pas proposé l’installation automatique. Ouvrez le menu ⋮ de Chrome et choisissez « Installer l’application » ou « Ajouter à l’écran d’accueil ».' },
    ar: { title: 'يتوفر تحديث لـ SharedCart', description: 'ثبّت تطبيق SharedCart أو حدّثه للحصول على أفضل تجربة. اضغط على الزر أدناه لبدء التثبيت.', button: 'تحديث / تثبيت التطبيق', close: 'إغلاق إشعار التحديث', fallback: 'لم يعرض المتصفح نافذة التثبيت تلقائيًا. افتح قائمة Chrome (⋮) واختر "تثبيت التطبيق" أو "إضافة إلى الشاشة الرئيسية".' },
    bn: { title: 'SharedCart আপডেট উপলব্ধ', description: 'সর্বোত্তম অভিজ্ঞতার জন্য SharedCart অ্যাপ ইনস্টল বা আপডেট করুন। ইনস্টল করতে নিচের বোতামে ট্যাপ করুন।', button: 'অ্যাপ আপডেট / ইনস্টল করুন', close: 'আপডেট বিজ্ঞপ্তি বন্ধ করুন', fallback: 'ব্রাউজার স্বয়ংক্রিয় ইনস্টল প্রম্পট দেখায়নি। Chrome-এর ⋮ মেনু খুলে “Install app” বা “Add to Home screen” বেছে নিন।' },
    pt: { title: 'Atualização do SharedCart disponível', description: 'Instale ou atualize o app SharedCart para a melhor experiência. Toque no botão abaixo para instalar.', button: 'Atualizar / Instalar app', close: 'Fechar aviso de atualização', fallback: 'O navegador não exibiu o aviso automático. Abra o menu ⋮ do Chrome e escolha “Instalar app” ou “Adicionar à tela inicial”.' },
    ru: { title: 'Доступно обновление SharedCart', description: 'Установите или обновите приложение SharedCart для лучшей работы. Нажмите кнопку ниже для установки.', button: 'Обновить / Установить', close: 'Закрыть уведомление об обновлении', fallback: 'Браузер не показал автоматический запрос установки. Откройте меню Chrome (⋮) и выберите «Установить приложение» или «Добавить на главный экран».' },
    ur: { title: 'SharedCart اپ ڈیٹ دستیاب ہے', description: 'بہترین تجربے کے لیے SharedCart ایپ انسٹال یا اپ ڈیٹ کریں۔ انسٹال کرنے کے لیے نیچے دیے گئے بٹن پر ٹیپ کریں۔', button: 'ایپ اپ ڈیٹ / انسٹال کریں', close: 'اپ ڈیٹ نوٹس بند کریں', fallback: 'براؤزر نے خودکار انسٹال پرامپٹ نہیں دکھایا۔ Chrome کا ⋮ مینو کھولیں اور “Install app” یا “Add to Home screen” منتخب کریں۔' }
};
let deferredInstallPrompt = null;
let appUpdateReturnFocus = null;
let appUpdateNoticeTimer = null;
let browserNotificationNoticeReturnFocus = null;

// Keep dismissal in both origin storage and a first-party cookie. Some mobile
// browsers can clear site storage while retaining the signed-in web app, which
// otherwise makes one-time notices reappear after every launch.
function hasSeenNotice(key) {
    try { if (localStorage.getItem(key) === 'seen') return true; } catch (error) {}
    const encoded = `${encodeURIComponent(key)}=seen`;
    return document.cookie.split(';').map(part => part.trim()).includes(encoded);
}
function markNoticeSeen(key) {
    try { localStorage.setItem(key, 'seen'); } catch (error) {}
    try { document.cookie = `${encodeURIComponent(key)}=seen; Max-Age=31536000; Path=/; SameSite=Lax; Secure`; } catch (error) {}
}

window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    deferredInstallPrompt = event;
});
window.addEventListener('appinstalled', () => {
    deferredInstallPrompt = null;
    $('#appUpdateModal').addClass('hidden');
    markNoticeSeen(APP_UPDATE_NOTICE_KEY);
    if (hasAuthenticatedSession) apiCall('POST', '/profile/announcements', { announcement_id: 'app_update_notice_v1' });
});

function isStandaloneApp() {
    return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
}

function appUpdateNoticeText(key) {
    const copy = APP_UPDATE_NOTICE_COPY[normalizeLanguage(currentLanguage)] || APP_UPDATE_NOTICE_COPY.en;
    return copy[key] || APP_UPDATE_NOTICE_COPY.en[key] || key;
}

function applyAppUpdateNoticeLanguage() {
    $('#appUpdateTitle').text(appUpdateNoticeText('title'));
    $('#appUpdateDescription').text(appUpdateNoticeText('description'));
    $('#btnInstallApp').text(appUpdateNoticeText('button'));
    $('#appUpdateClose').attr('aria-label', appUpdateNoticeText('close'));
    if (!$('#appUpdateFallback').hasClass('hidden')) $('#appUpdateFallback').text(appUpdateNoticeText('fallback'));
}

function showAppUpdateNotice() {
    appUpdateNoticeTimer = null;
    if (!hasAuthenticatedSession || isStandaloneApp() || $('#appUpdateModal').length === 0) return;
    if (hasSeenNotice(APP_UPDATE_NOTICE_KEY)) return;
    // Mark it as seen both locally and on the server so it never appears again across devices/browsers.
    markNoticeSeen(APP_UPDATE_NOTICE_KEY);
    apiCall('POST', '/profile/announcements', { announcement_id: 'app_update_notice_v1' });
    applyAppUpdateNoticeLanguage();
    appUpdateReturnFocus = document.activeElement;
    $('#appUpdateModal').removeClass('hidden');
    setTimeout(() => $('#btnInstallApp').trigger('focus'), 0);
}

function hideAppUpdateNotice() {
    $('#appUpdateModal').addClass('hidden');
    markNoticeSeen(APP_UPDATE_NOTICE_KEY);
    if (hasAuthenticatedSession) apiCall('POST', '/profile/announcements', { announcement_id: 'app_update_notice_v1' });
    if (appUpdateReturnFocus instanceof HTMLElement && document.contains(appUpdateReturnFocus)) appUpdateReturnFocus.focus();
    appUpdateReturnFocus = null;
    scheduleBrowserNotificationNotice();
}

function scheduleAppUpdateNotice() {
    if (!hasAuthenticatedSession || isStandaloneApp()) return;
    scheduleAndroidAppAnnouncement();
    if (appUpdateNoticeTimer || hasSeenNotice(APP_UPDATE_NOTICE_KEY)) return;
    apiCall('GET', '/profile/announcements')
        .done(response => {
            if (!response || response.app_update_notice_v1_dismissed) {
                markNoticeSeen(APP_UPDATE_NOTICE_KEY);
                return;
            }
            if (!appUpdateNoticeTimer && !hasSeenNotice(APP_UPDATE_NOTICE_KEY)) {
                appUpdateNoticeTimer = setTimeout(showAppUpdateNotice, 700);
            }
        });
}

function showAppInstallFallback() {
    $('#appUpdateFallback')
        .text(appUpdateNoticeText('fallback'))
        .removeClass('hidden');
}

function browserNotificationText(key) {
    const copy = BROWSER_NOTIFICATION_COPY[normalizeLanguage(currentLanguage)] || BROWSER_NOTIFICATION_COPY.en;
    return copy[key] || BROWSER_NOTIFICATION_COPY.en[key] || key;
}

function browserNotificationsSupported() {
    return 'Notification' in window && 'PushManager' in window && 'serviceWorker' in navigator;
}

function browserNotificationNoticeText(key) {
    const copy = BROWSER_NOTIFICATION_NOTICE_COPY[normalizeLanguage(currentLanguage)] || BROWSER_NOTIFICATION_NOTICE_COPY.en;
    return copy[key] || BROWSER_NOTIFICATION_NOTICE_COPY.en[key] || key;
}

function applyBrowserNotificationNoticeLanguage() {
    $('#browserNotificationNoticeTitle').text(browserNotificationNoticeText('title'));
    $('#browserNotificationNoticeDescription').text(browserNotificationNoticeText('description'));
    $('#btnOpenBrowserNotificationSettings').text(browserNotificationNoticeText('open'));
    $('#btnDismissBrowserNotificationNotice').text(browserNotificationNoticeText('dismiss'));
    $('#browserNotificationNoticeClose').attr('aria-label', browserNotificationNoticeText('close'));
}

function showBrowserNotificationNotice() {
    if (!hasAuthenticatedSession || !browserNotificationsSupported() || Notification.permission !== 'default') return;
    if (!$('#appUpdateModal').hasClass('hidden')) return;
    browserNotificationNoticeReturnFocus = document.activeElement;
    applyBrowserNotificationNoticeLanguage();
    $('#browserNotificationNotice').removeClass('hidden');
    setTimeout(() => $('#btnOpenBrowserNotificationSettings').trigger('focus'), 0);
}

function hideBrowserNotificationNotice(restoreFocus = true) {
    const $modal = $('#browserNotificationNotice');
    if ($modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    try { localStorage.setItem(BROWSER_NOTIFICATION_NOTICE_KEY, 'seen'); } catch (error) {}
    if (restoreFocus && browserNotificationNoticeReturnFocus instanceof HTMLElement && document.contains(browserNotificationNoticeReturnFocus)) browserNotificationNoticeReturnFocus.focus();
    browserNotificationNoticeReturnFocus = null;
}

function scheduleBrowserNotificationNotice() {
    if (!hasAuthenticatedSession || !browserNotificationsSupported() || Notification.permission !== 'default') return;
    try { if (localStorage.getItem(BROWSER_NOTIFICATION_NOTICE_KEY) === 'seen') return; } catch (error) {}
    setTimeout(showBrowserNotificationNotice, 800);
}

function updateBrowserNotificationSettings(result = '') {
    const supported = browserNotificationsSupported();
    const permission = supported ? Notification.permission : 'unsupported';
    let statusKey = result === 'failed' ? 'failed' : permission;
    if (statusKey === 'granted' || result === 'subscribed') statusKey = 'enabled';
    if (statusKey !== 'enabled' && statusKey !== 'default' && statusKey !== 'denied' && statusKey !== 'unsupported' && statusKey !== 'failed') statusKey = 'unsupported';

    $('#browserNotificationTitle, #browserNotificationsModalTitle').text(browserNotificationText('title'));
    $('#browserNotificationDescription').text(browserNotificationText('description'));
    let statusText = browserNotificationText(statusKey);
    if (statusKey === 'denied') statusText += ' ' + browserNotificationDeniedHelp();
    $('#browserNotificationStatus').text(statusText);
    $('#btnEnableBrowserNotifications')
        .text(browserNotificationText('enable'))
        .prop('disabled', statusKey === 'enabled' || statusKey === 'unsupported');
}

function browserNotificationDeniedHelp() {
    const userAgent = navigator.userAgent || '';
    if (/iPhone|iPad|iPod/i.test(userAgent)) return browserNotificationText('deniedHelpIos');
    if (/Android/i.test(userAgent)) return browserNotificationText('deniedHelpAndroid');
    return browserNotificationText('deniedHelpDesktop');
}

function normalizeLanguage(language) {
    const code = String(language || '').trim().toLowerCase().split('-')[0];
    const pack = window.SharedCartLanguages?.[code];
    return SUPPORTED_LANGUAGE_CODES.includes(code) && pack?.bundleVersion === LANGUAGE_BUNDLE_VERSION ? code : 'he';
}

function getLanguagePack(language = currentLanguage) {
    const english = window.SharedCartLanguages?.en || { main: {}, phrases: {}, dir: 'ltr', locale: 'en-US' };
    const selected = window.SharedCartLanguages?.[normalizeLanguage(language)] || english;
    return {
        ...english,
        ...selected,
        main: { ...english.main, ...(selected.main || {}) },
        phrases: { ...english.phrases, ...(selected.phrases || {}) }
    };
}

function mainText(key, variables = {}) {
    let value = String(getLanguagePack().main[key] || getLanguagePack('en').main[key] || key);
    Object.entries(variables).forEach(([name, replacement]) => {
        value = value.replaceAll(`{${name}}`, String(replacement));
    });
    return value;
}

function uiText(key, heVariables = [], otherVariables = heVariables) {
    const language = currentLanguage === 'he' ? 'he' : currentLanguage;
    const pack = getLanguagePack(language);
    let message = String(pack.phrases[key] || getLanguagePack('en').phrases[key] || key);
    const variables = currentLanguage === 'he' ? heVariables : otherVariables;
    variables.forEach((value, index) => { message = message.replaceAll(`{${index}}`, String(value)); });
    return message;
}

const RECIPE_ANNOUNCEMENT_COPY = {
    he: {label:'חדש בסל השיתופי',close:'סגור הודעת עדכון',source:'מתכון',destination:'רשימת קניות',tomatoes:'עגבניות',pasta:'פסטה',oliveOil:'שמן זית',title:'מהמתכון ישר לרשימת הקניות',description:'מצאתם מתכון שאהבתם? שתפו אותו עם SharedCart, והמערכת תזהה את המצרכים ותחשב את כמויות הקנייה עבורכם.',how:'איך זה עובד?',step1Title:'משתפים מתכון',step1Description:'מאתרי מתכונים, TikTok, Instagram או Facebook.',step2Title:'בוחרים את קבוצת הקניות',step2Description:'המערכת תזהה את המצרכים ותחשב את כמויות הקנייה.',step3Title:'מאשרים ומוסיפים לרשימה',step3Description:'עורכים שמות, משנים כמויות ובוחרים מה להוסיף.',reinstall:'חשוב: כדי ש-SharedCart יופיע בתפריט השיתוף בטלפון, יש להסיר את האפליקציה ולהתקין אותה מחדש לאחר העדכון.',ok:'הבנתי, מעולה!',footer:'SharedCart - קניות משותפות, פשוט יותר.',ios:'באייפון: כדי לשתף מתכונים ישירות, התקינו את SharedCart במסך הבית. קיצור הדרך יופיע כאן כאשר יוגדר.',android:'ב-Android יש להתקין את SharedCart כאפליקציה כדי שיופיע בתפריט השיתוף של המכשיר.'},
    en: {label:'New in SharedCart',close:'Close update announcement',source:'Recipe',destination:'Shopping list',tomatoes:'Tomatoes',pasta:'Pasta',oliveOil:'Olive oil',title:'From recipe straight to your shopping list',description:'Found a recipe you love? Share it with SharedCart and we will identify the ingredients and calculate the quantities for you.',how:'How does it work?',step1Title:'Share a recipe',step1Description:'From recipe sites, TikTok, Instagram, or Facebook.',step2Title:'Choose the shopping group',step2Description:'We identify ingredients and calculate the quantities.',step3Title:'Review and add to the list',step3Description:'Edit names, change quantities, and choose what to add.',reinstall:'Important: to make SharedCart appear in your phone’s Share menu, remove and reinstall the app after this update.',ok:'Got it, great!',footer:'SharedCart — shared shopping, made simple.',ios:'On iPhone: install SharedCart to your Home Screen to share recipes directly. The shortcut will appear here once configured.',android:'On Android, install SharedCart as an app so it appears in your device Share menu.'},
    zh: {label:'SharedCart 新功能',close:'关闭更新通知',source:'食谱',destination:'购物清单',tomatoes:'番茄',pasta:'意面',oliveOil:'橄榄油',title:'从食谱直接到购物清单',description:'发现喜欢的食谱？分享到 SharedCart，我们会识别食材并为您计算购买数量。',how:'如何使用？',step1Title:'分享食谱',step1Description:'来自食谱网站、TikTok、Instagram 或 Facebook。',step2Title:'选择购物群组',step2Description:'系统会识别食材并计算购买数量。',step3Title:'确认并加入清单',step3Description:'可编辑名称、修改数量并选择要加入的食材。',reinstall:'重要：要让 SharedCart 出现在手机分享菜单中，请在本次更新后删除并重新安装应用。',ok:'明白了！',footer:'SharedCart — 共享购物，更简单。',ios:'iPhone 用户：请将 SharedCart 安装到主屏幕以直接分享食谱。配置完成后快捷方式会显示在这里。',android:'Android 用户：请将 SharedCart 安装为应用，才能在设备分享菜单中显示。'},
    hi: {label:'SharedCart में नया',close:'अपडेट सूचना बंद करें',source:'रेसिपी',destination:'खरीदारी सूची',tomatoes:'टमाटर',pasta:'पास्ता',oliveOil:'जैतून का तेल',title:'रेसिपी से सीधे खरीदारी सूची तक',description:'कोई पसंदीदा रेसिपी मिली? उसे SharedCart के साथ साझा करें; हम सामग्री पहचानकर मात्रा की गणना करेंगे।',how:'यह कैसे काम करता है?',step1Title:'रेसिपी साझा करें',step1Description:'रेसिपी साइटों, TikTok, Instagram या Facebook से।',step2Title:'खरीदारी समूह चुनें',step2Description:'हम सामग्री पहचानकर मात्रा की गणना करेंगे।',step3Title:'जाँचें और सूची में जोड़ें',step3Description:'नाम बदलें, मात्रा बदलें और चुनें क्या जोड़ना है।',reinstall:'महत्वपूर्ण: SharedCart को फोन के Share मेनू में दिखाने के लिए, इस अपडेट के बाद ऐप हटाकर फिर से इंस्टॉल करें।',ok:'समझ गया!',footer:'SharedCart — साझा खरीदारी, आसान।',ios:'iPhone पर: रेसिपी सीधे साझा करने के लिए SharedCart को होम स्क्रीन पर इंस्टॉल करें। कॉन्फ़िगर होने पर शॉर्टकट यहाँ दिखेगा।',android:'Android पर SharedCart को ऐप के रूप में इंस्टॉल करें ताकि यह Share मेनू में दिखे।'},
    es: {label:'Novedad en SharedCart',close:'Cerrar anuncio de actualización',source:'Receta',destination:'Lista de compras',tomatoes:'Tomates',pasta:'Pasta',oliveOil:'Aceite de oliva',title:'De la receta directo a tu lista de compras',description:'¿Encontraste una receta que te encanta? Compártela con SharedCart y reconoceremos los ingredientes y calcularemos las cantidades.',how:'¿Cómo funciona?',step1Title:'Comparte una receta',step1Description:'Desde sitios de recetas, TikTok, Instagram o Facebook.',step2Title:'Elige el grupo de compras',step2Description:'Reconocemos los ingredientes y calculamos las cantidades.',step3Title:'Revisa y añade a la lista',step3Description:'Edita nombres, cambia cantidades y elige qué añadir.',reinstall:'Importante: para que SharedCart aparezca en el menú Compartir de tu teléfono, elimina y vuelve a instalar la app después de esta actualización.',ok:'¡Entendido!',footer:'SharedCart — compras compartidas, más simples.',ios:'En iPhone: instala SharedCart en la pantalla de inicio para compartir recetas directamente. El atajo aparecerá aquí cuando esté configurado.',android:'En Android, instala SharedCart como aplicación para que aparezca en el menú Compartir.'},
    fr: {label:'Nouveau dans SharedCart',close:'Fermer l’annonce de mise à jour',source:'Recette',destination:'Liste de courses',tomatoes:'Tomates',pasta:'Pâtes',oliveOil:'Huile d’olive',title:'De la recette directement à votre liste de courses',description:'Vous avez trouvé une recette qui vous plaît ? Partagez-la avec SharedCart : nous identifierons les ingrédients et calculerons les quantités.',how:'Comment ça marche ?',step1Title:'Partagez une recette',step1Description:'Depuis des sites de recettes, TikTok, Instagram ou Facebook.',step2Title:'Choisissez le groupe de courses',step2Description:'Nous identifions les ingrédients et calculons les quantités.',step3Title:'Vérifiez et ajoutez à la liste',step3Description:'Modifiez les noms, les quantités et choisissez quoi ajouter.',reinstall:'Important : pour que SharedCart apparaisse dans le menu Partager de votre téléphone, supprimez puis réinstallez l’application après cette mise à jour.',ok:'Compris !',footer:'SharedCart — les courses partagées, simplement.',ios:'Sur iPhone : installez SharedCart sur l’écran d’accueil pour partager directement des recettes. Le raccourci apparaîtra ici une fois configuré.',android:'Sur Android, installez SharedCart comme application pour qu’il apparaisse dans le menu Partager.'},
    ar: {label:'جديد في SharedCart',close:'إغلاق إعلان التحديث',source:'وصفة',destination:'قائمة التسوق',tomatoes:'طماطم',pasta:'معكرونة',oliveOil:'زيت زيتون',title:'من الوصفة مباشرة إلى قائمة التسوق',description:'وجدت وصفة أعجبتك؟ شاركها مع SharedCart وسنتعرّف على المكونات ونحسب الكميات لك.',how:'كيف يعمل؟',step1Title:'شارك وصفة',step1Description:'من مواقع الوصفات أو TikTok أو Instagram أو Facebook.',step2Title:'اختر مجموعة التسوق',step2Description:'نتعرّف على المكونات ونحسب الكميات.',step3Title:'راجع وأضف إلى القائمة',step3Description:'عدّل الأسماء والكميات واختر ما تريد إضافته.',reinstall:'مهم: لكي يظهر SharedCart في قائمة المشاركة على هاتفك، احذف التطبيق وأعد تثبيته بعد هذا التحديث.',ok:'فهمت، رائع!',footer:'SharedCart — تسوق مشترك ببساطة.',ios:'على iPhone: ثبّت SharedCart على الشاشة الرئيسية لمشاركة الوصفات مباشرة. سيظهر الاختصار هنا عند إعداده.',android:'على Android، ثبّت SharedCart كتطبيق ليظهر في قائمة المشاركة.'},
    bn: {label:'SharedCart-এ নতুন',close:'আপডেট ঘোষণা বন্ধ করুন',source:'রেসিপি',destination:'কেনাকাটার তালিকা',tomatoes:'টমেটো',pasta:'পাস্তা',oliveOil:'অলিভ তেল',title:'রেসিপি থেকে সরাসরি কেনাকাটার তালিকায়',description:'পছন্দের রেসিপি পেয়েছেন? SharedCart-এ শেয়ার করুন; আমরা উপকরণ চিনে পরিমাণ হিসাব করব।',how:'এটি কীভাবে কাজ করে?',step1Title:'রেসিপি শেয়ার করুন',step1Description:'রেসিপি সাইট, TikTok, Instagram বা Facebook থেকে।',step2Title:'কেনাকাটার গ্রুপ বেছে নিন',step2Description:'আমরা উপকরণ চিনে পরিমাণ হিসাব করব।',step3Title:'পর্যালোচনা করে তালিকায় যোগ করুন',step3Description:'নাম ও পরিমাণ বদলান এবং কী যোগ করবেন বেছে নিন।',reinstall:'গুরুত্বপূর্ণ: ফোনের Share মেনুতে SharedCart দেখতে এই আপডেটের পরে অ্যাপটি সরিয়ে আবার ইনস্টল করুন।',ok:'বুঝেছি!',footer:'SharedCart — যৌথ কেনাকাটা, সহজভাবে।',ios:'iPhone-এ: সরাসরি রেসিপি শেয়ার করতে Home Screen-এ SharedCart ইনস্টল করুন। সেটআপ হলে শর্টকাট এখানে দেখা যাবে।',android:'Android-এ SharedCart অ্যাপ হিসেবে ইনস্টল করুন যাতে এটি Share মেনুতে দেখা যায়।'},
    pt: {label:'Novidade no SharedCart',close:'Fechar anúncio de atualização',source:'Receita',destination:'Lista de compras',tomatoes:'Tomates',pasta:'Massa',oliveOil:'Azeite',title:'Da receita direto para a lista de compras',description:'Encontrou uma receita de que gosta? Compartilhe com o SharedCart e identificaremos os ingredientes e calcularemos as quantidades.',how:'Como funciona?',step1Title:'Compartilhe uma receita',step1Description:'De sites de receitas, TikTok, Instagram ou Facebook.',step2Title:'Escolha o grupo de compras',step2Description:'Identificamos os ingredientes e calculamos as quantidades.',step3Title:'Revise e adicione à lista',step3Description:'Edite nomes, altere quantidades e escolha o que adicionar.',reinstall:'Importante: para o SharedCart aparecer no menu Compartilhar do telefone, remova e instale novamente o app após esta atualização.',ok:'Entendi!',footer:'SharedCart — compras compartilhadas, mais simples.',ios:'No iPhone: instale o SharedCart na tela inicial para compartilhar receitas diretamente. O atalho aparecerá aqui quando for configurado.',android:'No Android, instale o SharedCart como app para ele aparecer no menu Compartilhar.'},
    ru: {label:'Новое в SharedCart',close:'Закрыть объявление об обновлении',source:'Рецепт',destination:'Список покупок',tomatoes:'Помидоры',pasta:'Паста',oliveOil:'Оливковое масло',title:'Из рецепта прямо в список покупок',description:'Нашли любимый рецепт? Поделитесь им с SharedCart — мы распознаем ингредиенты и рассчитаем количество.',how:'Как это работает?',step1Title:'Поделитесь рецептом',step1Description:'С сайтов рецептов, TikTok, Instagram или Facebook.',step2Title:'Выберите группу покупок',step2Description:'Мы распознаем ингредиенты и рассчитаем количество.',step3Title:'Проверьте и добавьте в список',step3Description:'Редактируйте названия, меняйте количество и выбирайте, что добавить.',reinstall:'Важно: чтобы SharedCart появился в меню «Поделиться» на телефоне, удалите и установите приложение заново после этого обновления.',ok:'Понятно!',footer:'SharedCart — совместные покупки проще.',ios:'На iPhone: установите SharedCart на экран «Домой», чтобы делиться рецептами напрямую. Ярлык появится здесь после настройки.',android:'На Android установите SharedCart как приложение, чтобы оно появилось в меню «Поделиться».'},
    ur: {label:'SharedCart میں نیا',close:'اپ ڈیٹ اعلان بند کریں',source:'ترکیب',destination:'خریداری کی فہرست',tomatoes:'ٹماٹر',pasta:'پاستا',oliveOil:'زیتون کا تیل',title:'ترکیب سے براہِ راست خریداری کی فہرست تک',description:'کوئی پسندیدہ ترکیب ملی؟ اسے SharedCart کے ساتھ شیئر کریں؛ ہم اجزا پہچان کر مقدار کا حساب کریں گے۔',how:'یہ کیسے کام کرتا ہے؟',step1Title:'ترکیب شیئر کریں',step1Description:'ترکیب سائٹس، TikTok، Instagram یا Facebook سے۔',step2Title:'خریداری گروپ منتخب کریں',step2Description:'ہم اجزا پہچان کر مقدار کا حساب کریں گے۔',step3Title:'جائزہ لے کر فہرست میں شامل کریں',step3Description:'نام اور مقدار تبدیل کریں اور منتخب کریں کیا شامل کرنا ہے۔',reinstall:'اہم: فون کے Share مینو میں SharedCart دکھانے کے لیے، اس اپ ڈیٹ کے بعد ایپ ہٹا کر دوبارہ انسٹال کریں۔',ok:'سمجھ گیا!',footer:'SharedCart — مشترکہ خریداری، آسان۔',ios:'iPhone پر: ترکیبیں براہِ راست شیئر کرنے کے لیے SharedCart کو Home Screen پر انسٹال کریں۔ ترتیب کے بعد شارٹ کٹ یہاں دکھے گا۔',android:'Android پر SharedCart کو ایپ کے طور پر انسٹال کریں تاکہ یہ Share مینو میں دکھے۔'}
};

function recipeAnnouncementText(key) {
    const language = normalizeLanguage(currentLanguage);
    return RECIPE_ANNOUNCEMENT_COPY[language]?.[key] || RECIPE_ANNOUNCEMENT_COPY.en[key] || key;
}

function applyRecipeAnnouncementLanguage() {
    const $modal = $('#recipeAnnouncementModal');
    if (!$modal.length) return;
    const pack = getLanguagePack();
    $modal.find('.recipe-announcement-card').attr('dir', pack.dir === 'rtl' ? 'rtl' : 'ltr');
    $modal.find('[data-recipe-announcement]').each(function () {
        $(this).text(recipeAnnouncementText($(this).data('recipe-announcement')));
    });
    $('#recipeAnnouncementClose').attr('aria-label', recipeAnnouncementText('close'));
}

function applyMainLanguage() {
    const pack = getLanguagePack();
    const text = pack.main;
    document.documentElement.lang = currentLanguage;
    document.documentElement.dir = pack.dir === 'rtl' ? 'rtl' : 'ltr';
    document.title = text.siteTitle;
    updateBrowserNotificationSettings();
    applyBrowserNotificationNoticeLanguage();

    $('#btnLanguage, #btnLanguageAuth').attr('aria-label', text.chooseLanguage).attr('title', text.chooseLanguage);
    $('.language-trigger-label').text(text.language);
    $('#languageTitle').text(text.chooseLanguage);
    $('#languageClose').attr('aria-label', text.close);
    $('.language-option').attr('aria-pressed', 'false').removeClass('is-selected')
        .filter(`[data-language="${currentLanguage}"]`).attr('aria-pressed', 'true').addClass('is-selected');

    $('.skip-link').text(text.skip);
    $('#btnBack').attr('aria-label', text.back);
    if (!currentGroupId) $('#hdrTitle').text(text.siteTitle);
    $('#btnLogin').text(text.login);
    updatePasswordToggleLabels();
    $('#btnShowRegister').text(text.registerLink);
    $('#btnShowForgotPassword').text(text.forgot);
    $('#btnRegister').text(text.register);
    $('#btnShowLogin').text(text.loginLink);
    $('#mobileMenuProfile span:last-child').text(text.profile);
    $('#btnLogout').text(text.logout);
    $('#btnGroupsLogout span').text(uiText('message003'));
    $('#mobileMenuLeave span:last-child').text(text.leaveGroup);
    $('#mobileMenuBack span:last-child').text(text.backToGroups);
    $('#btnRenameGroup').text(text.rename);
    $('#btnRenameGroup').attr('aria-label', text.rename);
    $('#btnGroupManage, #mobileMenuManage span:last-child, #groupAdminEyebrow').text(text.groupManagement);
    $('#btnGroupManage').attr('aria-label', text.groupManagement);
    $('#mobileMenuRename span:last-child').text(text.rename);
    $('#groupsListTitle').text(text.groupsTitle);
    $('#joinGroupTitle').text(text.joinGroup);
    $('#btnOpenCreateGroupLabel, #createGroupTitle').text(text.newGroup);
    $('#btnOpenCreateGroupHint').text(uiText('message004'));
    $('#btnOpenCreateGroup').attr('aria-label', text.newGroup);
    $('#createGroupClose').attr('aria-label', text.close);
    $('#createGroupDescription').text(uiText('message005'));
    $('#newGroupNameLabel').text(text.groupName);
    $('#btnCreateGroup').text(text.create);
    $('#btnJoinGroup').text(text.join);
    $('#quickStartTitle').text(uiText('message006'));
    $('.quick-start').attr('aria-label', uiText('message007'));
    $('.quick-start-template[data-group-template="weekly"]').text(uiText('message008'));
    $('.quick-start-template[data-group-template="roommates"]').text(uiText('message009'));
    $('.quick-start-template[data-group-template="friday"]').text(uiText('message010'));
    $('#btnScanJoinQr').attr('aria-label', uiText('message011')).find('span').text(uiText('message012'));
    $('#joinQrClose').attr('aria-label', uiText('message013'));
    $('#joinQrTitle').text(uiText('message014'));
    $('#joinQrStatus').text(uiText('message015'));
    $('#joinPendingTitle').text(uiText('message016'));
    $('#btnPendingBack').text(uiText('message017'));
    const hePlaceholder = normalizeLanguage(currentLanguage) === 'he' ? 'הוספת פריט חדש...' : text.itemPlaceholder;
    $('#newItemName').attr({placeholder: hePlaceholder, 'aria-label': hePlaceholder});
    $('#newItemQtyStepper').attr('aria-label', text.quantity);
    $('#addItemForm .add-btn').attr({'aria-label': text.addItem, title: text.addItem});
    $('.nav-btn[data-tab="items"] span:last-child').text(text.list);
    $('.nav-btn[data-tab="activity"] span:last-child').text(text.history);
    $('.nav-btn[data-tab="kitchen"] span:last-child').text(uiText('message018'));
    $('.nav-btn[data-tab="members"] span:last-child').text(text.members);
    $('.nav-btn[data-tab="share"] span:last-child').text(text.share);
    $('.staple-toggle span').text(uiText('message019'));
    $('#newItemStaple').attr('aria-label', uiText('message020'));
    $('.auth-title').text(text.siteTitle);
    $('.auth-sub').first().text(text.authSub);
    $('.auth-benefits').attr('aria-label', uiText('message021'));
    $('.auth-benefits span').eq(0).text(uiText('message022'));
    $('.auth-benefits span').eq(1).text(uiText('message023'));
    $('.auth-benefits span').eq(2).text(uiText('message024'));
    $('#btnAbout').text(uiText('message029')).attr('href', currentLanguage && currentLanguage !== 'he' ? `about.html?lang=${encodeURIComponent(currentLanguage)}` : 'about.html');
    $('.auth-legal-links a').eq(0).text(uiText('message030'));
    $('.auth-legal-links a').eq(1).text(uiText('message031'));
    $('label[for="loginEmail"]').text(text.loginIdentifier);
    $('label[for="regEmail"], label[for="forgotEmail"], label[for="resetEmail"]').text(text.email);
    $('#loginEmail').attr('placeholder', text.loginIdentifier);
    $('label[for="loginPassword"], label[for="regPassword"]').text(text.password);
    $('label[for="newPassword"]').text(text.newPassword);
    $('label[for="regUsername"], label[for="profileUsername"]').text(text.username);
    $('label[for="regPasswordConfirm"], label[for="newPasswordConfirm"]').text(text.confirmPassword);
    $('label[for="resetCode"]').text(text.verificationCode);
    $('#loginPassword, #regPassword, #newPassword').attr('placeholder', text.minPassword);
    $('#regUsername').attr('placeholder', text.yourName);
    $('#regPasswordConfirm, #newPasswordConfirm').attr('placeholder', text.passwordAgain);
    $('#btnSendResetCode').text(text.sendCode);
    $('#btnBackToLoginFromForgot, #btnBackToLoginFromReset, #btnBackToLoginFromNewPassword').text(text.backToLogin);
    $('#btnVerifyResetCode').text(text.verifyCode);
    $('#formNewPassword .section-label').text(text.changePassword);
    $('#newPasswordHint').text(text.codeVerified);
    $('#btnResetPassword').text(text.changePasswordButton);
    $('#newGroupName').attr('placeholder', text.groupName);
    $('#joinInviteLink').attr('placeholder', text.invitePlaceholder);
    $('#btnCopyLink').text(text.copy);
    $('#btnShareClose').attr('aria-label', text.close);
    $('#existingItemTitle').text(text.existingItem);
    $('#btnExistingItemAdd').text(text.addExisting);
    $('#btnExistingItemCancel').text(text.cancel);
    $('#emptyState span').text(text.emptyList);
    $('#btnLeaveGroup').text(text.leaveGroup);
    $('#screenActivity .section-label').text(text.history);
    $('#btnClearActivity').text(text.clearHistory);
    $('#activityEmpty').text(text.noActivity);
    $('#screenMembers .section-label').text(text.groupMembers);
    $('#membersEmpty').text(text.noMembers);
    $('#btnDeleteGroup').text(text.deleteGroup);
    $('#groupAdminTitle').text(text.groupAdminTitle);
    $('#btnGroupAdminBack').text(text.backToList);
    $('#groupAdminEmailTitle').text(text.emailNotifications);
    $('#groupAdminEmailDescription').text(text.emailNotificationsDescription);
    $('#groupEmailNotificationsLabel').text(text.emailNotificationsLabel);
    $('#androidAppAnnouncementTitle').text(text.androidAppTitle || 'SharedCart for Android');
    $('#androidAppAnnouncementDesc, #profileAndroidAppDesc').text(text.androidAppDesc || '');
    $('#btnDownloadAndroidAppAnnouncement').text(text.androidAppDownload || 'Download Android App').attr('href', ANDROID_APP_URL);
    $('#profileAndroidAppLink').empty().append(tablerIcon('download'), document.createTextNode(text.androidAppDownload || 'Download Android App')).attr('href', ANDROID_APP_URL);
    $('#androidAppAnnouncementHint').text(text.androidAppHint || '');
    $('#androidAppAnnouncementClose').attr('aria-label', text.close);
    $('#btnAndroidApp, #btnAndroidAppAuth')
        .attr('aria-label', text.androidAppDownload || 'Download Android App')
        .attr('title', text.androidAppDownload || 'Download Android App');
    $('#btnAndroidAppAuth').toggleClass('hidden', isStandaloneApp());
    $('#btnAndroidApp').toggleClass('hidden', isStandaloneApp() || !$('#btnBack').hasClass('hidden'));
    $('.app-download-trigger-label').text(text.androidAppButton || 'App');
    $('#profileAndroidAppSection').toggleClass('hidden', !/Android/i.test(navigator.userAgent || '') || isStandaloneApp());
    $('#groupAdminMembersTitle').text(text.manageMembers);
    $('#groupAdminContentTitle').text(text.manageContent);
    $('#groupAdminContentDescription').text(text.manageContentDescription);
    $('.mobile-menu-secondary').attr('aria-label', text.moreActions);
    $('#uiAlertTitle').text(text.message);
    $('#uiAlertOk').text(text.ok);
    $('#uiAlertCancel').text(text.cancel);
    $('#profileTitle').text(text.profile);
    $('#profileLanguage').empty().append(tablerIcon('language-hiragana'), document.createTextNode(text.language + ' · ' + getLanguagePack().name));
    $('#profileLogout').empty().append(tablerIcon('logout'), document.createTextNode(text.logout));
    $('#profilePhotoPreview').attr('aria-label', text.profilePhotoView);
    $('#profilePhotoEdit').attr('aria-label', text.profilePhoto);
    $('#profileNameLabel').text(text.username);
    $('#profilePhotoChoose').text(text.profilePhotoChoose);
    $('#profilePhotoCamera').text(text.profilePhotoCamera);
    $('#profilePhotoRemove').text(text.profilePhotoRemove);
    $('#profileCropTitle').text(text.profilePhotoCropTitle);
    $('#profileCropZoomLabel').text(text.profilePhotoZoom);
    $('#profileCropSave').text(text.saveChanges);
    $('#profileCropCancel').text(text.cancel);
    $('#profileCropClose').attr('aria-label', text.close || text.cancel);
    $('.profile-description').text(text.profileDescription);
    $('#profileUsername').attr('placeholder', text.username);
    $('#btnSaveProfile').text(text.saveChanges);
    $('#btnCancelProfile').text(text.cancel);
    $('#profilePasswordTitle').text(text.changePassword);
    $('#profileCurrentPasswordLabel').text(text.currentPassword);
    $('#profileNewPasswordLabel').text(text.newPassword);
    $('#profilePasswordConfirmLabel').text(text.confirmNewPassword);
    $('#profileCurrentPassword').attr('placeholder', text.currentPassword);
    $('#profileNewPassword').attr('placeholder', text.minPassword);
    $('#profilePasswordConfirm').attr('placeholder', text.newPasswordAgain);
    $('#btnChangeProfilePassword').text(text.changePasswordButton);
    $('#itemActionsTitle').text(text.itemActions);
    $('#itemActionCommentsText, #btnAddCommentFromModal').text(text.addComment);
    $('#btnItemActionReport .item-action-text').text(text.reportItem);
    $('#btnItemActionDelete .item-action-text').text(text.deleteItem);
    $('#itemActionTypeText').text(itemTypeText(itemActionsContext?.isStaple ? 'item_make_regular' : 'item_make_staple'));
    $('#commentsTitle').text(text.commentsTitle);
    $('#commentsEmpty').text(text.noComments);
    $('#commentComposerTitle').text(text.commentTitle);
    $('#commentComposerLabel').text(text.commentLabel);
    $('#commentComposerBody').attr('placeholder', text.commentPlaceholder);
    $('#btnSubmitComment').text(text.saveComment);
    $('#btnCancelComment').text(text.cancel);
    $('#reportTitle').text(text.report);
    $('.report-label').text(text.reportReason);
    $('#reportReason').attr('placeholder', text.reportPlaceholder);
    $('#btnSubmitReport').text(text.sendReport);
    $('#btnCancelReport').text(text.cancel);
    $('#btnPickItemImage').attr('aria-label', text.addImage);
    $('#btnNotifications').attr('aria-label', text.notifications);
    $('#btnHomeProfile').attr('aria-label', text.profile);
    $('#btnProfile').attr('aria-label', text.profile);
    $('#btnLogout').attr('aria-label', text.logout);
    $('#btnGroupMenu').attr('aria-label', text.moreActions);
    $('#profilePasswordTitle').text(text.accountSecurity);
    $('#profilePasswordModalTitle').text(text.changePassword);
    $('#profilePasswordModalClose').attr('aria-label', text.close || text.cancel);
    $('#browserNotificationsModalClose').attr('aria-label', text.close || text.cancel);
    $('#profilePasswordIntro').text(text.passwordEmailIntro);
    $('#btnStartProfilePasswordChange').empty().append(tablerIcon('key'), document.createTextNode(text.changePassword));
    $('#profilePasswordCodeLabel').text(text.verificationCode);
    $('#btnVerifyProfilePasswordCode').text(text.verifyCode);
    $('#btnResendProfilePasswordCode').text(text.resend);
    $('#profileNewPasswordLabel').text(text.newPassword);
    $('#profilePasswordConfirmLabel').text(text.confirmNewPassword);
    $('#btnConfirmProfilePasswordChange').text(text.saveNewPassword);
    $('#btnAdminDashboard').attr({'aria-label': text.admin, title: text.admin});
    $('#adminDashboardLabel').text(text.admin);
    applyAppUpdateNoticeLanguage();
    applyBrowserNotificationNoticeLanguage();
    $('#kitchenTitle').text(uiText('message032'));
    $('.kitchen-eyebrow span').text(uiText('message018'));
    $('#kitchenCameraClose').attr('aria-label', uiText('message033'));
    $('#btnKitchenCameraCapture').text(uiText('message034'));
    $('#btnKitchenChooseImage').text(uiText('message035'));
    updateItemListTabs();
    $('#addItemForm').attr('aria-label', text.addItem);
    $('#bottomNav').attr('aria-label', uiText('message036'));
    $('#memberJoinRequestList').attr('aria-label', uiText('message037'));
    $('#memberJoinRequestList').prev().find('h3').text(uiText('message037'));
    $('#memberJoinRequestsEmpty').text(uiText('message038'));
    $('#groupMemberLimit').closest('.group-admin-card').find('h3').text(uiText('message039'));
    $('#groupMemberLimit').closest('.group-admin-card').find('p').text(uiText('message040'));
$('#groupMemberLimit').closest('label').contents().filter(function () { return this.nodeType === Node.TEXT_NODE; }).first().replaceWith(uiText('message041'));
    $('#groupAdminMemberList').attr('aria-label', text.manageMembers);
    $('#groupAdminMembersEmpty').text(uiText('message042'));
    $('#groupAdminContentList').attr('aria-label', text.manageContent);
    $('#groupAdminContentEmpty').text(uiText('message043'));
    $('#btnDeleteMyAccount').empty().append(tablerIcon('trash'), document.createTextNode(uiText('message044')));
    $('#itemActionImageText').text(uiText('message002'));
    $('#itemListTabs').attr('aria-label', uiText('message045'));
    $('#btnItemActionStapleInfo .item-action-text').text(uiText('message046'));
    $('#shareChoiceClose').attr('aria-label', uiText('message047'));
    $('#shareChoiceTitle').text(uiText('message048'));
    $('#btnShareLinkMode span').text(uiText('message049'));
    $('#btnShareQrMode span').text(uiText('message050'));
    $('#btnCopyInviteMessage').text(uiText('message051'));
    $('.share-qr-help').text(uiText('message052'));
    $('#shareQrCode').attr('aria-label', uiText('message053'));
    updateHomeProfileName();
    $('#profileClose, #itemActionsClose, #commentsClose, #commentComposerClose, #reportClose, #imagePreviewClose').attr('aria-label', text.close);
    applyRecipeAnnouncementLanguage();
}

function updateAdminDashboardButton() {
    $('#btnAdminDashboard').toggleClass('hidden', currentUserRole !== 'admin' || !currentAdminPath);
}

function loadCurrentProfile() {
    const profileStateVersion = authStateVersion;

    return apiCall('GET', '/profile/me')
        .done(profile => {
            if (profileStateVersion !== authStateVersion) return;
            hasAuthenticatedSession = true;
            currentUserId = Number(profile.id) || null;
            if (currentUserId) sessionStorage.setItem(OFFLINE_ID_KEY, String(currentUserId));
            currentUsername = String(profile.username || '');
            currentProfilePhoto = safeProfilePhoto(profile.profile_image_path);
            renderProfilePhoto();
            currentUserEmail = String(profile.email || '').trim().toLowerCase();
            updateHomeProfileName();
            currentUserRole = String(profile.role || 'user');
            currentAdminPath = currentUserRole === 'admin' ? String(profile.admin_path || '') : '';
            updateAdminDashboardButton();
            reportClientDiagnostic('client_version');
            let pendingLanguage = '';
            try { pendingLanguage = localStorage.getItem(LANGUAGE_PENDING_KEY) || ''; } catch (error) {}
            if (pendingLanguage && SUPPORTED_LANGUAGE_CODES.includes(pendingLanguage)) {
                setLanguage(pendingLanguage, { persistRemote: true });
            } else {
                setLanguage(profile.preferred_language || currentLanguage, { persistRemote: false });
            }
            loadJoinExpiryNotices();
        })
        .fail(() => {
            if (profileStateVersion !== authStateVersion) return;
            hasAuthenticatedSession = false;
            resetJoinExpiryNotices();
            currentUsername = '';
            currentUserRole = 'user';
            currentUserEmail = '';
            updateHomeProfileName();
            currentAdminPath = '';
            updateAdminDashboardButton();
        });
}

let currentGroupId        = null;
let currentGroupCanRename = false;
let currentGroupCanDelete = false;
let currentGroupName      = '';
let currentUserId         = null;
let cachedGroups          = [];
let itemsLoadRequestId    = 0;
let lastForegroundSyncAt  = 0;
let currentItemListTab    = 'shopping';
let cachedGroupItems      = [];
let authStateVersion      = 0;
let hasAuthenticatedSession = false;
let currentUsername       = '';
let currentUserEmail      = '';
let currentUserRole       = 'user';
let currentAdminPath      = '';
let storedLanguage        = 'he';
try { storedLanguage = localStorage.getItem(LANGUAGE_STORAGE_KEY) || 'he'; } catch (error) {}
let currentLanguage       = normalizeLanguage(storedLanguage);
let pollTimer             = null;
let serverClockOffsetMs   = 0;
let resetSessionToken     = sessionStorage.getItem('cg_reset_token') || '';
let resetSessionEmail     = sessionStorage.getItem('cg_reset_email') || '';
let pendingExistingItem   = null;
let pendingNewItemImage   = null;
let imagePreviewReturnFocus = null;
let imagePreviewZoom = 1;
let imagePreviewPanX = 0;
let imagePreviewPanY = 0;

function applyImagePreviewTransform() {
    const $img = $('#imagePreviewImage');
    if (!$img.length) return;
    $img.css('transform', `translate(${imagePreviewPanX}px, ${imagePreviewPanY}px) scale(${imagePreviewZoom})`);
    $img.toggleClass('is-zoomed', imagePreviewZoom > 1.01);
}

function resetImagePreviewZoom() {
    imagePreviewZoom = 1;
    imagePreviewPanX = 0;
    imagePreviewPanY = 0;
    applyImagePreviewTransform();
}

function setImagePreviewZoom(nextZoom) {
    const clamped = Math.min(4, Math.max(1, Number(nextZoom) || 1));
    imagePreviewZoom = clamped;
    if (clamped <= 1.01) {
        imagePreviewZoom = 1;
        imagePreviewPanX = 0;
        imagePreviewPanY = 0;
    } else {
        const imgEl = document.getElementById('imagePreviewImage');
        const maxPanX = imgEl ? (imgEl.clientWidth * (clamped - 1)) / 2 : 0;
        const maxPanY = imgEl ? (imgEl.clientHeight * (clamped - 1)) / 2 : 0;
        imagePreviewPanX = Math.min(maxPanX, Math.max(-maxPanX, imagePreviewPanX));
        imagePreviewPanY = Math.min(maxPanY, Math.max(-maxPanY, imagePreviewPanY));
    }
    applyImagePreviewTransform();
}
let profileReturnFocus      = null;
let currentProfilePhoto = '';
let profilePhotoBusy = false;
let autoOpenSingleGroup = true;
let commentsReturnFocus     = null;
let commentsModalItemId     = null;
let commentsModalItemName   = '';
let commentComposerReturnFocus = null;
let commentComposerContext     = null;
let commentComposerOnAdded     = null;
let itemActionsReturnFocus   = null;
let itemActionsContext       = null;
let reportReturnFocus         = null;
let reportContext             = null;
let notificationsPanelOpen = false;
let profilePasswordResetToken = '';
let profilePasswordCodeSent = false;
let kitchenCameraStream = null;
let shareChoiceReturnFocus = null;
let joinQrCameraStream = null;
let joinQrScanFrame = null;
let languageReturnFocus = null;
let recipeImportReturnFocus = null;
let recipeImportGroupId = null;
let recipeImportPollTimer = null;
let recipeImportProgressTimer = null;
let recipeImportStartedAt = 0;
let recipeImportPollInFlight = false;
let recipeImportReviewData = null;
let recipeAnnouncementReturnFocus = null;
let recipeAnnouncementChecked = false;
let joinExpiryNotices = [];
let joinExpiryRequest = null;
const JOIN_EXPIRY_COPY = {
    he: {message: name => `בקשת ההצטרפות שלך${name ? ` לקבוצה "${name}"` : ''} פגה לאחר שבוע ללא אישור. כדי להצטרף, יש לבקש קישור הזמנה חדש.`, acknowledge: 'הבנתי', error: 'לא ניתן לסמן את ההתראה כנקראה. נסו שוב.', stale: 'בקשת ההצטרפות אינה זמינה או שפג תוקפה.'},
    en: {message: name => `Your request to join${name ? ` "${name}"` : ' the group'} expired after 7 days without approval. Ask for a new invitation link to join.`, acknowledge: 'Got it', error: 'Could not acknowledge the notice. Try again.', stale: 'The join request is no longer available or has expired.'},
    ar: {message: name => `انتهت صلاحية طلب انضمامك${name ? ` إلى "${name}"` : ' إلى المجموعة'} بعد أسبوع دون موافقة. اطلب رابط دعوة جديداً للانضمام.`, acknowledge: 'حسناً', error: 'تعذر تأكيد الإشعار. حاول مرة أخرى.', stale: 'طلب الانضمام لم يعد متاحاً أو انتهت صلاحيته.'},
    es: {message: name => `Tu solicitud para unirte${name ? ` a "${name}"` : ' al grupo'} caducó tras 7 días sin aprobación. Pide un nuevo enlace de invitación para unirte.`, acknowledge: 'Entendido', error: 'No se pudo confirmar el aviso. Inténtalo de nuevo.', stale: 'La solicitud de unión ya no está disponible o ha caducado.'},
    fr: {message: name => `Votre demande pour rejoindre${name ? ` « ${name} »` : ' le groupe'} a expiré après 7 jours sans approbation. Demandez un nouveau lien d’invitation pour rejoindre le groupe.`, acknowledge: 'Compris', error: 'Impossible de confirmer la notification. Réessayez.', stale: 'La demande d’adhésion n’est plus disponible ou a expiré.'},
    pt: {message: name => `Seu pedido para entrar${name ? ` em "${name}"` : ' no grupo'} expirou após 7 dias sem aprovação. Peça um novo link de convite para entrar.`, acknowledge: 'Entendi', error: 'Não foi possível confirmar o aviso. Tente novamente.', stale: 'O pedido de entrada não está mais disponível ou expirou.'},
    ru: {message: name => `Ваш запрос на вступление${name ? ` в «${name}»` : ' в группу'} истек через 7 дней без одобрения. Попросите новую ссылку-приглашение.`, acknowledge: 'Понятно', error: 'Не удалось подтвердить уведомление. Попробуйте снова.', stale: 'Запрос на вступление больше недоступен или истек.'},
    zh: {message: name => `你加入${name ? `「${name}」` : '该群组'}的申请已超过 7 天未获批准并已过期。请重新获取邀请链接。`, acknowledge: '知道了', error: '无法确认该通知，请重试。', stale: '该入群申请已不可用或已过期。'},
    hi: {message: name => `${name ? `"${name}"` : 'समूह'} में शामिल होने का आपका अनुरोध 7 दिनों तक स्वीकृति न मिलने पर समाप्त हो गया। जुड़ने के लिए नया आमंत्रण लिंक मांगें।`, acknowledge: 'ठीक है', error: 'सूचना स्वीकार नहीं की जा सकी। फिर से प्रयास करें।', stale: 'शामिल होने का अनुरोध अब उपलब्ध नहीं है या समाप्त हो गया है।'},
    bn: {message: name => `${name ? `"${name}"` : 'গ্রুপে'} যোগ দেওয়ার আপনার অনুরোধ ৭ দিন অনুমোদন না পাওয়ায় মেয়াদোত্তীর্ণ হয়েছে। যোগ দিতে নতুন আমন্ত্রণ লিংক চান।`, acknowledge: 'বুঝেছি', error: 'বিজ্ঞপ্তি নিশ্চিত করা যায়নি। আবার চেষ্টা করুন।', stale: 'যোগ দেওয়ার অনুরোধটি আর উপলব্ধ নেই বা মেয়াদোত্তীর্ণ হয়েছে।'},
    ur: {message: name => `${name ? `"${name}"` : 'گروپ'} میں شامل ہونے کی آپ کی درخواست 7 دن تک منظوری نہ ملنے پر ختم ہو گئی۔ شامل ہونے کے لیے نیا دعوت نامہ لنک مانگیں۔`, acknowledge: 'سمجھ گیا', error: 'اطلاع کی تصدیق نہیں ہو سکی۔ دوبارہ کوشش کریں۔', stale: 'شامل ہونے کی درخواست اب دستیاب نہیں یا ختم ہو چکی ہے۔'}
};
function joinExpiryCopy() { return JOIN_EXPIRY_COPY[currentLanguage] || JOIN_EXPIRY_COPY.en; }
function resetJoinExpiryNotices() {
    joinExpiryNotices = [];
    joinExpiryRequest = null;
    $('#joinExpiryNotices').empty().addClass('hidden');
}
function renderJoinExpiryNotices() {
    const $container = $('#joinExpiryNotices').empty();
    $container.toggleClass('hidden', !hasAuthenticatedSession || !joinExpiryNotices.length);
    if (!hasAuthenticatedSession) return;
    const copy = joinExpiryCopy();
    joinExpiryNotices.forEach(notice => {
        const $message = $('<span role="status">').text(copy.message(String(notice.group_name || '')));
        const $button = $('<button type="button" class="offline-sync-retry">').text(copy.acknowledge);
        $button.on('click', () => {
            const user = currentUserId, version = authStateVersion;
            $button.prop('disabled', true);
            apiCall('POST', '/profile/join-expiry-notices', {notice_id: String(notice.id)})
                .done(() => {
                    if (!hasAuthenticatedSession || user !== currentUserId || version !== authStateVersion) return;
                    joinExpiryRequest = null;
                    joinExpiryNotices = joinExpiryNotices.filter(item => String(item.id) !== String(notice.id));
                    renderJoinExpiryNotices();
                    loadJoinExpiryNotices();
                })
                .fail(() => {
                    if (!hasAuthenticatedSession || user !== currentUserId || version !== authStateVersion) return;
                    $button.prop('disabled', false);
                    alert(copy.error);
                });
        });
        $container.append($('<div class="offline-sync-status">').append($message, $button));
    });
}
function loadJoinExpiryNotices() {
    if (!hasAuthenticatedSession || !currentUserId || !navigator.onLine || document.hidden || joinExpiryRequest) return;
    const user = currentUserId, version = authStateVersion;
    const request = apiCall('GET', '/profile/join-expiry-notices');
    joinExpiryRequest = request;
    request.done(response => {
        if (!hasAuthenticatedSession || user !== currentUserId || version !== authStateVersion || joinExpiryRequest !== request) return;
        const next = Array.isArray(response?.notices) ? response.notices : [];
        if (JSON.stringify(next) !== JSON.stringify(joinExpiryNotices)) {
            joinExpiryNotices = next;
            renderJoinExpiryNotices();
        }
    }).always(() => { if (joinExpiryRequest === request) joinExpiryRequest = null; });
}
const shareLinkCache = new Map();
const shareLinkRequests = new Map();

// API
function apiCall(method, endpoint, data) {
    const requestId = createOfflineId();
    const opts = {
        url: API + endpoint,
        method,
        contentType: 'application/json',
        cache: false,
        headers: {'X-Request-ID': requestId}
    };
    if (data !== undefined) opts.data = JSON.stringify(data);
    return $.ajax(opts).fail(xhr => {
        if (xhr.status === 503 && xhr.responseJSON && xhr.responseJSON.maintenance) {
            showMaintenanceOverlay(xhr.responseJSON.message);
            return;
        }
        if (xhr.status === 401 && hasAuthenticatedSession && !String(endpoint || '').startsWith('/auth/')) handleUnauthorized();
    });
}

const MAINTENANCE_I18N = {
    he: {
        title: 'האתר בשיפוצים',
        message: 'האתר נמצא כרגע בשיפוצים ותחזוקה. לא ניתן להשתמש באתר כרגע, נחזור לפעילות בהקדם.',
        retry: 'נסה שוב'
    },
    en: {
        title: 'Site Under Maintenance',
        message: 'The site is currently under maintenance and temporarily unavailable. Please try again soon.',
        retry: 'Try again'
    },
    ar: {
        title: 'الموقع قيد الصيانة',
        message: 'الموقع قيد الصيانة والتحديث حالياً ولا يمكن استخدامه الآن. سنعود للعمل قريباً.',
        retry: 'حاول مرة أخرى'
    },
    ru: {
        title: 'Технические работы',
        message: 'Сайт сейчас находится на техническом обслуживании и временно недоступен. Попробуйте позже.',
        retry: 'Повторить'
    },
    es: {
        title: 'Sitio en mantenimiento',
        message: 'El sitio está en mantenimiento y no está disponible temporalmente. Vuelve a intentarlo pronto.',
        retry: 'Reintentar'
    },
    fr: {
        title: 'Site en maintenance',
        message: 'Le site est actuellement en maintenance et temporairement indisponible. Veuillez réessayer bientôt.',
        retry: 'Réessayer'
    },
    pt: {
        title: 'Site em manutenção',
        message: 'O site está em manutenção no momento e temporariamente indisponível. Tente novamente em breve.',
        retry: 'Tentar novamente'
    },
    zh: {
        title: '网站维护中',
        message: '网站正在维护升级，暂时无法使用，请稍后再试。',
        retry: '重试'
    },
    hi: {
        title: 'साइट रखरखाव में है',
        message: 'साइट अभी रखरखाव के कारण अस्थायी रूप से अनुपलब्ध है। कृपया कुछ समय बाद पुनः प्रयास करें।',
        retry: 'पुनः प्रयास करें'
    },
    bn: {
        title: 'সাইট রক্ষণাবেক্ষণ চলছে',
        message: 'সাইটটি বর্তমানে রক্ষণাবেক্ষণের কারণে সাময়িকভাবে বন্ধ আছে। অনুগ্রহ করে কিছুক্ষণ পর আবার চেষ্টা করুন।',
        retry: 'আবার চেষ্টা করুন'
    },
    ur: {
        title: 'سائٹ زیرِ مرمت ہے',
        message: 'سائٹ اس وقت مرمت اور دیکھ بھال کے باعث عارضی طور پر دستیاب نہیں ہے۔ براہِ کرم جلد دوبارہ کوشش کریں۔',
        retry: 'دوبارہ کوشش کریں'
    }
};

function showMaintenanceOverlay(message) {
    const $overlay = $('#maintenanceOverlay');
    if (!$overlay.length) return;
    const lang = normalizeLanguage(currentLanguage);
    const copy = MAINTENANCE_I18N[lang] || MAINTENANCE_I18N.en;
    const rawMsg = String(message || '').trim();
    const isDefaultServerMsg = !rawMsg || rawMsg === MAINTENANCE_I18N.he.message;
    $('#maintenanceTitle').text(copy.title);
    $('#maintenanceMessage').text(isDefaultServerMsg ? copy.message : rawMsg);
    $('#btnMaintenanceRetry').text(copy.retry);
    $overlay.removeClass('hidden');
}

function checkMaintenanceMode() {
    return $.ajax({ url: API + '/maintenance', method: 'GET', cache: false })
        .done(res => {
            if (res && res.enabled) showMaintenanceOverlay(res.message);
            else $('#maintenanceOverlay').addClass('hidden');
        });
}

$('#btnMaintenanceRetry').on('click', () => {
    checkMaintenanceMode().done(res => {
        if (res && !res.enabled) location.reload();
    });
});

$(() => { checkMaintenanceMode(); });

function reportClientDiagnostic(type, payload = {}) {
    if (!hasAuthenticatedSession || type === 'frontend_exception' && payload.__reporting) return;
    const body = {type, frontend_version: SHARED_CART_FRONTEND_VERSION, service_worker_version: 'sharedcart-shell-v65-profile', ...payload};
    // Diagnostic delivery is intentionally best-effort and never feeds its own failures back into telemetry.
    $.ajax({url: API + '/diagnostics', method:'POST', contentType:'application/json', data:JSON.stringify(body), timeout:4000, headers:{'X-Request-ID':createOfflineId()}});
}
window.addEventListener('error', event => reportClientDiagnostic('frontend_exception',{message:String(event.message||'JavaScript error').slice(0,500)}));
window.addEventListener('unhandledrejection', event => reportClientDiagnostic('promise_rejection',{message:String(event.reason?.message||event.reason||'Unhandled promise rejection').slice(0,500)}));
window.addEventListener('online', () => reportClientDiagnostic('client_version',{state:'online'}));
window.addEventListener('offline', () => reportClientDiagnostic('client_version',{state:'offline'}));

function apiUpload(method, endpoint, formData) {
    const opts = {
        url: API + endpoint,
        method,
        data: formData,
        processData: false,
        contentType: false
    };
    return $.ajax(opts).fail(xhr => {
        if (xhr.status === 503 && xhr.responseJSON && xhr.responseJSON.maintenance) {
            showMaintenanceOverlay(xhr.responseJSON.message);
            return;
        }
        if (xhr.status === 401 && hasAuthenticatedSession && !String(endpoint || '').startsWith('/auth/')) handleUnauthorized();
    });
}

function pushKeyBytes(value) {
    const padding = '='.repeat((4 - value.length % 4) % 4);
    const decoded = atob((value + padding).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(decoded, character => character.charCodeAt(0));
}

function subscribeBrowserPush({ requestPermission = false } = {}) {
    if (!browserNotificationsSupported()) return Promise.resolve('unsupported');
    if (Notification.permission === 'denied') return Promise.resolve('denied');
    const request = Notification.permission === 'default'
        ? (requestPermission ? Notification.requestPermission() : Promise.resolve('default'))
        : Promise.resolve(Notification.permission);
    return request.then(permission => {
        if (permission !== 'granted') return permission;
        return Promise.all([navigator.serviceWorker.ready, apiCall('GET', '/push')]);
    }).then(result => {
        if (!Array.isArray(result)) return result;
        const [registration, settings] = result;
        return registration.pushManager.getSubscription().then(subscription => subscription || registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: pushKeyBytes(settings.public_key) }));
    }).then(subscription => {
        if (!subscription || typeof subscription === 'string') return subscription;
        const supportedEncodings = typeof PushManager !== 'undefined' && Array.isArray(PushManager.supportedContentEncodings) ? PushManager.supportedContentEncodings : [];
        const contentEncoding = supportedEncodings[0] || 'aes128gcm';
        return apiCall('POST', '/push', { ...subscription.toJSON(), contentEncoding }).then(() => 'subscribed');
    }).catch(() => 'failed');
}

function setLanguage(language, { persistRemote = true } = {}) {
    const selectedLanguage = normalizeLanguage(language);
    currentLanguage = selectedLanguage;

    try {
        localStorage.setItem(LANGUAGE_STORAGE_KEY, selectedLanguage);
        if (persistRemote) localStorage.setItem(LANGUAGE_PENDING_KEY, selectedLanguage);
        else localStorage.removeItem(LANGUAGE_PENDING_KEY);
    } catch (error) {}

    applyMainLanguage();
    renderJoinExpiryNotices();
    if (!$('#screenGroups').hasClass('hidden')) renderGroups(cachedGroups);
    if (currentGroupId && !$('#screenItems').hasClass('hidden')) renderVisibleItems();
    if (currentGroupId && !$('#screenActivity').hasClass('hidden')) loadActivity();
    if (currentGroupId && !$('#screenKitchen').hasClass('hidden')) loadKitchen();
    if (currentGroupId && !$('#screenMembers').hasClass('hidden')) loadMembers();
    if (currentGroupId && !$('#screenGroupAdmin').hasClass('hidden')) loadGroupManagement();
    if (notificationsPanelOpen) loadNotifications();
    if (recipeImportReviewData && !$('#recipeImportReviewStep').hasClass('hidden')) renderRecipeImportReview(recipeImportReviewData);
    refreshRelativeTimes();
    updateOfflineStatus();

    if (persistRemote && hasAuthenticatedSession) {
        apiCall('PATCH', '/profile/language', { language: selectedLanguage })
            .done(() => {
                try { localStorage.removeItem(LANGUAGE_PENDING_KEY); } catch (error) {}
            });
    }
}

function showLanguageModal(trigger) {
    languageReturnFocus = trigger || document.activeElement;
    $('#languageModal').removeClass('hidden');
    $('body').addClass('language-modal-open');
    const $selected = $('.language-option.is-selected').first();
    ($selected.length ? $selected : $('.language-option').first()).trigger('focus');
}

function hideLanguageModal() {
    const $modal = $('#languageModal');
    if ($modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    $('body').removeClass('language-modal-open');
    if (languageReturnFocus && document.contains(languageReturnFocus)) languageReturnFocus.focus();
    languageReturnFocus = null;
}

$('#btnLanguage, #btnLanguageAuth').on('click', function () { showLanguageModal(this); });
$('#languageClose').on('click', hideLanguageModal);
$('#languageModal').on('click', event => {
    if (event.target && event.target.id === 'languageModal') hideLanguageModal();
});
$('.language-option').on('click', function () {
    setLanguage($(this).attr('data-language'));
    hideLanguageModal();
});


// Offline shopping state. The authentication token remains in the HttpOnly cookie.
// Cache keys are scoped to the authenticated user and wiped on explicit logout.
const OFFLINE_PREFIX = 'sharedcart_offline_v2_';
const OFFLINE_ID_KEY = 'sharedcart_offline_current_user';
const SEEN_COMMENTS_PREFIX = 'sharedcart_seen_comments_v1_';

// Seen acknowledgments belong to the current user and device. A new comment
// changes the fingerprint, so an earlier acknowledgment no longer hides it.
function seenCommentKey() {
    return currentUserId ? SEEN_COMMENTS_PREFIX + currentUserId : null;
}
function commentFingerprint(item) {
    if (!item || !Number(item.comment_count) || !item.latest_comment_body) return '';
    return JSON.stringify([
        Number(item.comment_count), item.latest_comment_created_at || item.latest_comment_ts || '',
        item.latest_comment_user || '', item.latest_comment_body
    ]);
}
function hasSeenItemComments(item) {
    const key = seenCommentKey();
    const fingerprint = commentFingerprint(item);
    if (!key || !fingerprint || !currentGroupId) return false;
    try {
        const seen = JSON.parse(localStorage.getItem(key) || '{}');
        return seen[`${currentGroupId}:${item.id}`] === fingerprint;
    } catch (err) { return false; }
}
function acknowledgeItemComments(item) {
    const key = seenCommentKey();
    const fingerprint = commentFingerprint(item);
    if (!key || !fingerprint || !currentGroupId) return;
    try {
        const seen = JSON.parse(localStorage.getItem(key) || '{}');
        seen[`${currentGroupId}:${item.id}`] = fingerprint;
        localStorage.setItem(key, JSON.stringify(seen));
    } catch (err) { /* If storage is unavailable, the reminder still works. */ }
}
let offlineSyncRunning = false;
let offlineLoadFailed = false;
let noteReminderContext = null;

function offlineStoreKey() {
    return currentUserId ? OFFLINE_PREFIX + String(currentUserId) : null;
}
function readOfflineStore() {
    const key = offlineStoreKey();
    if (!key) return { groups: {}, queue: [] };
    try {
        const parsed = JSON.parse(localStorage.getItem(key) || '{}');
        return {
            groups: parsed.groups && typeof parsed.groups === 'object' ? parsed.groups : {},
            queue: Array.isArray(parsed.queue) ? parsed.queue : []
        };
    } catch (err) { return { groups: {}, queue: [] }; }
}
function writeOfflineStore(store) {
    const key = offlineStoreKey();
    if (!key) return false;
    try {
        localStorage.setItem(key, JSON.stringify(store));
        return true;
    } catch (err) {
        alert(uiText('message058'));
        return false;
    }
}
function clearOfflineUserStorage() {
    const key = offlineStoreKey();
    if (key) localStorage.removeItem(key);
    sessionStorage.removeItem(OFFLINE_ID_KEY);
}
function isConnectionFailure(xhr) {
    return !navigator.onLine || (xhr && Number(xhr.status) === 0);
}
function cacheGroupItems(groupId, items, suggestions) {
    if (!currentUserId) return;
    const store = readOfflineStore();
    store.groups[String(groupId)] = {
        items: items,
        suggestions: Array.isArray(suggestions) ? suggestions : [],
        cached_at: Date.now()
    };
    // Keep only the last eight groups in this user's device cache.
    const groupIds = Object.keys(store.groups);
    if (groupIds.length > 8) {
        groupIds.sort((a, b) => (store.groups[b]?.cached_at || 0) - (store.groups[a]?.cached_at || 0));
        groupIds.slice(8).forEach(id => delete store.groups[id]);
    }
    writeOfflineStore(store);
}
function loadCachedGroup(groupId) {
    const cache = readOfflineStore().groups[String(groupId)];
    if (!cache || !Array.isArray(cache.items)) return false;
    cachedGroupItems = cache.items;
    if (Array.isArray(cache.suggestions)) renderSuggestions(cache.suggestions);
    renderVisibleItems();
    return true;
}
function createOfflineId() {
    if (crypto && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    // Browser supports HTTPS because the PWA service worker requires it.
    const values = new Uint8Array(16);
    crypto.getRandomValues(values);
    values[6] = (values[6] & 15) | 64;
    values[8] = (values[8] & 63) | 128;
    const hex = Array.from(values, v => v.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`;
}
function currentPendingActions(groupId = currentGroupId) {
    return readOfflineStore().queue.filter(action => Number(action.groupId) === Number(groupId));
}
function visibleItemsWithPending() {
    const items = cachedGroupItems.map(item => ({...item}));
    const byId = new Map(items.map(item => [Number(item.id), item]));
    for (const action of currentPendingActions()) {
        const isFailed = action.state === 'failed';
        // Normal online requests are optimistic and do not need a sync warning.
        const warnSync = isFailed || !navigator.onLine || offlineLoadFailed;
        const statusLabel = !warnSync ? '' : isFailed ? uiText('message059') : uiText('message060');
        if (action.type === 'add') {
            if (items.some(item => item.client_request_id === action.id)) continue;
            const payload = action.payload || {};
            const temp = {
                id: action.localId, name: payload.name, quantity: payload.quantity,
                base_quantity: payload.quantity, is_completed: 0,
                is_not_needed: payload.is_not_needed ? 1 : 0,
                is_staple: payload.is_staple ? 1 : 0,
                created_by: currentUserId, creator: currentUsername || '',
                created_ts: action.createdAt / 1000,
                comment_count: 0, my_contribution_qty: 0, total_limit: 10,
                total_remaining: 10 - payload.quantity, _pending: statusLabel,
                _temporary: true
            };
            items.unshift(temp);
            byId.set(Number(temp.id), temp);
        } else {
            const item = byId.get(Number(action.itemId));
            if (!item) continue;
            if (action.type === 'complete') {
                item.is_completed = 1;
                item.completed_ts = action.createdAt / 1000;
            } else if (action.type === 'uncomplete') {
                item.is_completed = 0;
            } else if (action.type === 'move') {
                item.is_not_needed = action.payload.is_not_needed ? 1 : 0;
                item.is_completed = 0;
            }
            item._pending = statusLabel;
        }
    }
    return items;
}
function queueOfflineAction(action) {
    if (!currentUserId || !currentGroupId) {
        alert(uiText('message061'));
        return false;
    }
    const store = readOfflineStore();
    const entry = {
        id: createOfflineId(),
        groupId: Number(currentGroupId),
        createdAt: Date.now(),
        state: 'pending',
        ...action
    };
    store.queue.push(entry);
    if (!writeOfflineStore(store)) return false;
    renderVisibleItems();
    updateOfflineStatus();
    if (navigator.onLine) syncOfflineQueue();
    return true;
}
function updateOfflineStatus() {
    const $bar = $('#offlineSyncStatus');
    if (!$bar.length) return;
    if (!currentGroupId || $('#screenItems').hasClass('hidden')) {
        $bar.addClass('hidden'); return;
    }
    const all = currentPendingActions();
    const failed = all.filter(a => a.state === 'failed').length;
    const pending = all.length - failed;
    const disconnected = !navigator.onLine || offlineLoadFailed;
    const delayed = all.find(a => a.state === 'pending' && a.retryAt > Date.now());
    // Do not flash a warning for every normally connected, in-flight request.
    if (!disconnected && !failed && !delayed) { $bar.addClass('hidden'); return; }
    let message = disconnected ? mainText('networkUnavailable') : '';
    if (pending) message += (message ? ' ' : '') + uiText('message062', [pending], [pending]);
    if (delayed && !disconnected && !failed && delayed.error) message += ' (' + String(delayed.error).slice(0, 120) + ')';
    if (failed) {
        message += (message ? ' ' : '') + uiText('message063', [failed], [failed]);
        const detail = all.find(a => a.state === 'failed')?.error;
        if (detail && !disconnected) message += ' (' + String(detail).slice(0, 120) + ')';
    }
    $('#offlineSyncMessage').text(message);
    $('#btnOfflineSyncRetry').toggleClass('hidden', !failed && !pending);
    $('#btnOfflineSyncDiscard').toggleClass('hidden', !failed);
    $bar.removeClass('hidden');
}
function removeOfflineEntry(id) {
    const store = readOfflineStore();
    store.queue = store.queue.filter(entry => entry.id !== id);
    writeOfflineStore(store);
}
// Match confirmed additions by request UUID, never by product name.
function reconcileConfirmedAdds(groupId, items) {
    const confirmed = new Set(items.map(item => item.client_request_id).filter(Boolean));
    if (!confirmed.size) return;
    const store = readOfflineStore();
    const remaining = store.queue.filter(entry => !(entry.type === 'add' && Number(entry.groupId) === Number(groupId) && confirmed.has(entry.id)));
    if (remaining.length !== store.queue.length) { store.queue = remaining; writeOfflineStore(store); }
}
function offlineSyncError(xhr) {
    const status = Number(xhr?.status) || 0;
    if (status === 0) return mainText('networkUnavailable');
    // A successful HTTP status with malformed JSON is not a network failure.
    if (status >= 200 && status < 300) return currentLanguage === 'he' ? `תשובת שרת לא תקינה (HTTP ${status})` : `Invalid server response (HTTP ${status})`;
    return `${apiErr(xhr)} (HTTP ${status})`;
}
function offlineRetryable(xhr) {
    const status = Number(xhr?.status) || 0;
    return status === 0 || status === 408 || status === 429 || status >= 500 || (status >= 200 && status < 300);
}
async function syncOfflineQueue() {
    if (offlineSyncRunning || !navigator.onLine || !hasAuthenticatedSession || !currentUserId) return;
    offlineSyncRunning = true;
    const userId = currentUserId;
    const sessionVersion = authStateVersion;
    const sameSession = () => hasAuthenticatedSession && userId === currentUserId && sessionVersion === authStateVersion;
    let changed = false;
    let attempted = false;
    try {
        while (navigator.onLine && sameSession()) {
            // Preserve ordering for each group; another group can continue independently.
            const pending = readOfflineStore().queue.filter(entry => entry.state === 'pending');
            const action = pending.find((entry, i) => (!entry.retryAt || entry.retryAt <= Date.now()) && !pending.slice(0,i).some(previous => Number(previous.groupId) === Number(entry.groupId)));
            if (!action) break;
            attempted = true;
            let request;
            if (action.type === 'add') {
                request = apiCall('POST', '/items', {...action.payload, group_id: action.groupId, client_request_id: action.id});
            } else if (action.type === 'complete' || action.type === 'uncomplete') {
                request = apiCall('PATCH', `/items/${action.itemId}/${action.type}`);
            } else if (action.type === 'move') {
                request = apiCall('PATCH', `/items/${action.itemId}/list-status`, action.payload);
            } else {
                const store = readOfflineStore();
                const entry = store.queue.find(item => item.id === action.id);
                if (entry) { entry.state = 'failed'; entry.error = 'Unsupported action'; if (!writeOfflineStore(store)) break; }
                continue;
            }
            try {
                const response = await request;
                if (!sameSession()) break;
                // Do not acknowledge an HTML login page or empty success response.
                if (action.type === 'add' && !(Number(response?.id) > 0)) throw {status: 200};
                removeOfflineEntry(action.id);
                changed = true;
                if (action.type === 'complete' && response?.email_notification === 'failed') alert(uiText('message064'));
                offlineLoadFailed = false;
            } catch (xhr) {
                if (!sameSession()) break;
                if (action.type === 'add' && navigator.onLine && Number(xhr?.status) !== 401) {
                    try {
                        const receipt = await apiCall('GET', `/items?group_id=${action.groupId}&client_request_id=${encodeURIComponent(action.id)}`);
                        if (!sameSession()) break;
                        if (receipt?.confirmed === true && Number(receipt.id) > 0) {
                            removeOfflineEntry(action.id);
                            changed = true;
                            offlineLoadFailed = false;
                            continue;
                        }
                    } catch (receiptError) { if (!sameSession()) break; }
                }
                if (Number(xhr?.status) === 401) break;
                const store = readOfflineStore();
                const entry = store.queue.find(item => item.id === action.id);
                if (entry) {
                    entry.error = offlineSyncError(xhr);
                    if (offlineRetryable(xhr)) {
                        entry.attempts = (Number(entry.attempts) || 0) + 1;
                        // Backoff 5s, 10s, 20s ... up to 60s, using existing polling.
                        entry.retryAt = Date.now() + Math.min(60000, 5000 * 2 ** Math.min(4, entry.attempts - 1));
                        offlineLoadFailed = isConnectionFailure(xhr);
                    } else { entry.state = 'failed'; }
                    if (!writeOfflineStore(store)) break;
                }
                if (!navigator.onLine) break;
            }
            if (Number(currentGroupId) === Number(action.groupId)) updateOfflineStatus();
        }
    } finally {
        offlineSyncRunning = false;
        if (sameSession()) {
            updateOfflineStatus();
            if (changed && navigator.onLine && currentGroupId) loadItems();
            else if (attempted && currentGroupId) renderVisibleItems();
        }
    }
}
$('#btnOfflineSyncRetry').on('click', function () {
    const store = readOfflineStore();
    store.queue.filter(a => Number(a.groupId) === Number(currentGroupId)).forEach(a => { a.state = 'pending'; delete a.error; delete a.retryAt; delete a.attempts; });
    if (writeOfflineStore(store)) { updateOfflineStatus(); syncOfflineQueue(); }
});
$('#btnOfflineSyncDiscard').on('click', async function () {
    const store = readOfflineStore();
    const failures = store.queue.filter(a => Number(a.groupId) === Number(currentGroupId) && a.state === 'failed');
    if (!failures.length) return;
    if (!(await showStyledConfirm(uiText('message065')))) return;
    store.queue = store.queue.filter(a => !failures.some(f => f.id === a.id));
    if (writeOfflineStore(store)) { renderVisibleItems(); updateOfflineStatus(); }
});
window.addEventListener('online', () => {
    offlineLoadFailed = false;
    if (!hasAuthenticatedSession) return;
    loadCurrentProfile().done(() => {
        syncOfflineQueue();
        if (currentGroupId) loadItems();
    });
});
window.addEventListener('offline', () => { offlineLoadFailed = true; updateOfflineStatus(); });
function refreshCurrentGroupSync() {
    if (document.hidden || !navigator.onLine || !hasAuthenticatedSession || !currentGroupId) return;
    const now = Date.now();
    if (now - lastForegroundSyncAt < 1000) return;
    lastForegroundSyncAt = now;
    loadItems();
    loadNotifications();
    syncOfflineQueue();
}
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) {
        refreshCurrentGroupSync();
        loadJoinExpiryNotices();
        resumeRecipeImportPolling();
    }
});
window.addEventListener('focus', () => { refreshCurrentGroupSync(); resumeRecipeImportPolling(); loadJoinExpiryNotices(); });
setInterval(loadJoinExpiryNotices, 60000);
window.addEventListener('pageshow', () => { refreshCurrentGroupSync(); resumeRecipeImportPolling(); });
window.addEventListener('online', () => resumeRecipeImportPolling());
window.addEventListener('storage', event => {
    if (event.key !== offlineStoreKey() || !currentGroupId) return;
    if (readOfflineStore().groups[String(currentGroupId)]?.items) {
        cachedGroupItems = readOfflineStore().groups[String(currentGroupId)].items;
    }
    renderVisibleItems();
    updateOfflineStatus();
});

const nativeAlert = window.alert.bind(window);
let styledDialogResolve = null;
let styledDialogReturnFocus = null;
function setStyledAlertIcon(type = 'warning') {
    const isSuccess = type === 'success';
    const iconName = isSuccess ? 'check' : 'alert-triangle';
    const $icon = $('#uiAlertIcon');
    const $svg = $icon.find('svg');

    $icon.toggleClass('is-success', isSuccess).toggleClass('is-warning', !isSuccess);
    $svg.attr('class', `icon icon-tabler icon-tabler-${iconName} tabler-icon`);
    $svg.find('use').attr('href', `/img/tabler-icons.svg#tabler-${iconName}`);
}

function showStyledAlert(message, title = uiText('message066'), type = 'warning') {
    const $modal = $('#uiAlertModal');
    if (!$modal.length) {
        nativeAlert(String(message ?? ''));
        return;
    }
    if (styledDialogResolve) {
        styledDialogResolve(false);
        styledDialogResolve = null;
    }
    styledDialogReturnFocus = document.activeElement;
    setStyledAlertIcon(type);
    $('#uiAlertTitle').text(title);
    $('#uiAlertText').text(String(message ?? ''));
    $('#uiAlertCancel').addClass('hidden');
    $('#uiAlertOk').text(mainText('ok'));
    $modal.removeClass('hidden');
    $('#uiAlertOk').trigger('focus');
}
window.alert = showStyledAlert;

function showStyledConfirm(message, title = mainText('areYouSure'), confirmLabel = mainText('confirm')) {
    const $modal = $('#uiAlertModal');
    if (!$modal.length) {
        nativeAlert(String(message ?? ''));
        return Promise.resolve(false);
    }

    if (styledDialogResolve) styledDialogResolve(false);
    styledDialogReturnFocus = document.activeElement;
    setStyledAlertIcon('warning');
    $('#uiAlertTitle').text(title);
    $('#uiAlertText').text(String(message ?? ''));
    $('#uiAlertCancel').removeClass('hidden').text(mainText('cancel'));
    $('#uiAlertOk').text(confirmLabel);
    $modal.removeClass('hidden');
    $('#uiAlertCancel').trigger('focus');

    return new Promise(resolve => { styledDialogResolve = resolve; });
}

function hideStyledAlert(confirmed = false) {
    const $modal = $('#uiAlertModal');
    if ($modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    $('#uiAlertCancel').addClass('hidden');
    if (styledDialogResolve) {
        const resolve = styledDialogResolve;
        styledDialogResolve = null;
        resolve(!!confirmed);
    }
    if (styledDialogReturnFocus && document.contains(styledDialogReturnFocus)) styledDialogReturnFocus.focus();
    styledDialogReturnFocus = null;
}

$(document).on('keydown', event => {
    if (!$('#imagePreviewModal').hasClass('hidden')) {
        if (event.key === 'Escape') { hideImagePreview(); return; }
        if (imagePreviewGallery.length > 1 && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
            event.preventDefault();
            stepImagePreview(event.key === 'ArrowRight' ? 1 : -1);
            return;
        }
    }
    if (event.key === 'Escape') {
        if (!$('#appUpdateModal').hasClass('hidden')) {
            hideAppUpdateNotice();
            return;
        }
        if (!$('#androidAppAnnouncementModal').hasClass('hidden')) {
            hideAndroidAppAnnouncement();
            return;
        }
        if (!$('#browserNotificationNotice').hasClass('hidden')) {
            hideBrowserNotificationNotice();
            return;
        }
        if (!$('#recipeAnnouncementModal').hasClass('hidden')) {
            hideRecipeAnnouncement();
            return;
        }
        if (!$('#languageModal').hasClass('hidden')) {
            hideLanguageModal();
            return;
        }
        if (!$('#uiAlertModal').hasClass('hidden')) {
            hideStyledAlert(false);
            return;
        }
        if (!$('#itemNoteReminderModal').hasClass('hidden')) {
            closeNoteReminder();
            return;
        }
        if (!$('#commentComposerModal').hasClass('hidden')) {
            hideCommentComposer();
            return;
        }
        hideExistingItemSheet();
        hideStyledAlert();
        hideImagePreview();
        hideKitchenCamera();
        hideShareChoice();
        hideJoinQrScanner();
        hideProfilePasswordModal();
        hideProfileModal();
        hideCommentsModal();
        hideItemActionsModal();
        hideReportModal();
        hideCreateGroupModal();
        closeMobileGroupMenu();
    }

    if (event.key === 'Tab' && !$('#appUpdateModal').hasClass('hidden')) {
        const focusable = $('#appUpdateModal').find('button:visible').toArray();
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    } else if (event.key === 'Tab' && !$('#browserNotificationNotice').hasClass('hidden')) {
        const focusable = $('#browserNotificationNotice').find('button:visible').toArray();
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    } else if (event.key === 'Tab' && !$('#recipeAnnouncementModal').hasClass('hidden')) {
        const focusable = $('#recipeAnnouncementModal').find('button:visible').toArray();
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    } else if (event.key === 'Tab' && !$('#languageModal').hasClass('hidden')) {
        const focusable = $('#languageModal').find('button:visible').toArray();
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    } else if (event.key === 'Tab' && !$('#uiAlertModal').hasClass('hidden')) {
        const focusable = $('#uiAlertModal').find('button:visible').toArray();
        if (!focusable.length) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
});

$('#uiAlertOk').on('click', () => hideStyledAlert(true));
$('#uiAlertCancel').on('click', () => hideStyledAlert(false));
$('#uiAlertModal').on('click', event => {
    if (event.target && event.target.id === 'uiAlertModal') hideStyledAlert(false);
});

function renderImagePreviewSlide() {
    const current = imagePreviewGallery[imagePreviewIndex];
    if (!current) return;
    resetImagePreviewZoom();
    $('#imagePreviewImage')
        .attr('src', current.src)
        .attr('alt', current.title ? uiText('message067', [current.title], [current.title]) : uiText('message068'));
    $('#imagePreviewTitle')
        .text(current.title)
        .toggleClass('hidden', !current.title);
    const hasMulti = imagePreviewGallery.length > 1;
    $('#imagePreviewPrev, #imagePreviewNext').toggleClass('hidden', !hasMulti);
    $('#imagePreviewCounter')
        .text(hasMulti ? `${imagePreviewIndex + 1} / ${imagePreviewGallery.length}` : '')
        .toggleClass('hidden', !hasMulti);
}

function stepImagePreview(delta) {
    if (imagePreviewGallery.length <= 1) return;
    imagePreviewIndex = (imagePreviewIndex + delta + imagePreviewGallery.length) % imagePreviewGallery.length;
    renderImagePreviewSlide();
}

function showImagePreview(src, itemName, trigger) {
    showImagePreviewGallery([{ src, title: itemName }], 0, trigger);
}

function showImagePreviewGallery(items, startIndex, trigger) {
    const cleanItems = (Array.isArray(items) ? items : [])
        .map(item => ({
            src: String(item && item.src || '').trim(),
            title: String(item && item.title || '').trim()
        }))
        .filter(item => item.src);
    if (!cleanItems.length) return;

    imagePreviewReturnFocus = trigger || document.activeElement;
    imagePreviewGallery = cleanItems;
    imagePreviewIndex = Math.max(0, Math.min(Number(startIndex) || 0, cleanItems.length - 1));
    renderImagePreviewSlide();
    $('#imagePreviewModal').removeClass('hidden');
    $('body').addClass('image-preview-open');
    $('#imagePreviewClose').trigger('focus');
}

function hideImagePreview() {
    const $modal = $('#imagePreviewModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;

    $modal.addClass('hidden');
    $modal.removeClass('kitchen-image-preview');
    imagePreviewGallery = [];
    imagePreviewIndex = 0;
    $('#imagePreviewPrev, #imagePreviewNext, #imagePreviewCounter').addClass('hidden');
    resetImagePreviewZoom();
    $('#imagePreviewImage').attr('src', '').attr('alt', '');
    $('body').removeClass('image-preview-open');

    if (imagePreviewReturnFocus && document.contains(imagePreviewReturnFocus)) {
        imagePreviewReturnFocus.focus();
    }
    imagePreviewReturnFocus = null;
}


function clearProfileFeedback() {
    $('#profileError, #profilePasswordError, #profilePasswordModalError').text('').addClass('hidden');
    $('#profileMessage, #profilePasswordMessage, #profilePasswordNewMessage').text('').addClass('hidden');
    $('#profileUsername, #profilePasswordCode, #profileNewPassword, #profilePasswordConfirm').removeAttr('aria-invalid');
}

function maskEmail(email) {
    const value = String(email || '').trim();
    const parts = value.split('@');
    if (parts.length !== 2) return value;
    const local = parts[0];
    const visible = local.length <= 2 ? local.slice(0, 1) : local.slice(0, 2);
    return `${visible}${'*'.repeat(Math.max(2, local.length - visible.length))}@${parts[1]}`;
}

function updateHomeProfileName() {
    const label = currentUsername
        ? uiText('message069', [currentUsername], [currentUsername])
        : uiText('message070');
    $('#homeProfileName').text(label);
    $('#profileDisplayName').text(currentUsername);
}

function resetProfilePasswordFlow() {
    profilePasswordResetToken = '';
    profilePasswordCodeSent = false;
    $('#profilePasswordCode, #profileNewPassword, #profilePasswordConfirm').val('');
    $('#profilePasswordVerification, #profilePasswordNewFields').addClass('hidden');
    $('#btnStartProfilePasswordChange').removeClass('hidden').prop('disabled', false).empty().append(tablerIcon('key'), document.createTextNode(uiText('message071')));
    clearProfileFeedback();
}

function safeProfilePhoto(value) {
    const photo = String(value || '');
    return /^\/api\/profile\/photo\?user_id=[1-9][0-9]*&v=[a-f0-9]{32}$/.test(photo) ? photo : '';
}

function fillProfileAvatar($element, photo) {
    $element.empty();
    if (photo) {
        $('<img>').attr({src: photo, alt: ''}).on('error', () => $element.empty().append(tablerIcon('user-check'))).appendTo($element);
    } else $element.append(tablerIcon('user-check'));
}

function renderProfilePhoto() {
    $('#btnProfile, #profilePhotoPreview').each(function () { fillProfileAvatar($(this), currentProfilePhoto); });
    $('#profilePhotoRemove').toggleClass('hidden', !currentProfilePhoto);
}

async function cropProfilePhoto(file) {
    const bitmap = await createImageBitmap(file);
    const modal = $('#profileCropModal');
    const canvas = document.getElementById('profileCropCanvas');
    const viewport = document.getElementById('profileCropViewport');
    const zoomInput = document.getElementById('profileCropZoom');
    const size = 280;
    const baseScale = Math.max(size / bitmap.width, size / bitmap.height);
    let zoom = 1;
    let tx = 0;
    let ty = 0;
    let dragging = false;
    let lastX = 0;
    let lastY = 0;

    function clampOffsets() {
        const scale = baseScale * zoom;
        const maxTx = Math.max(0, (bitmap.width * scale - size) / 2);
        const maxTy = Math.max(0, (bitmap.height * scale - size) / 2);
        tx = Math.max(-maxTx, Math.min(maxTx, tx));
        ty = Math.max(-maxTy, Math.min(maxTy, ty));
    }

    function draw() {
        clampOffsets();
        const ctx = canvas.getContext('2d');
        const scale = baseScale * zoom;
        const drawW = bitmap.width * scale;
        const drawH = bitmap.height * scale;
        const dx = (size - drawW) / 2 + tx;
        const dy = (size - drawH) / 2 + ty;
        ctx.fillStyle = '#0f172a';
        ctx.fillRect(0, 0, size, size);
        ctx.drawImage(bitmap, dx, dy, drawW, drawH);
    }

    zoomInput.value = '1';
    draw();
    modal.removeClass('hidden');

    return await new Promise(resolve => {
        function cleanup(result) {
            modal.addClass('hidden');
            viewport.removeEventListener('pointerdown', onDown);
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            window.removeEventListener('pointercancel', onUp);
            viewport.removeEventListener('wheel', onWheel);
            zoomInput.removeEventListener('input', onZoom);
            $('#profileCropSave').off('click.crop');
            $('#profileCropCancel, #profileCropClose').off('click.crop');
            bitmap.close();
            resolve(result);
        }

        function onDown(e) {
            dragging = true;
            lastX = e.clientX;
            lastY = e.clientY;
            viewport.setPointerCapture?.(e.pointerId);
        }
        function onMove(e) {
            if (!dragging) return;
            tx += e.clientX - lastX;
            ty += e.clientY - lastY;
            lastX = e.clientX;
            lastY = e.clientY;
            draw();
        }
        function onUp() { dragging = false; }
        function onZoom() {
            zoom = Math.max(1, Math.min(3, Number(zoomInput.value) || 1));
            draw();
        }
        function onWheel(e) {
            e.preventDefault();
            zoom = Math.max(1, Math.min(3, zoom + (e.deltaY < 0 ? 0.1 : -0.1)));
            zoomInput.value = String(zoom);
            draw();
        }

        viewport.addEventListener('pointerdown', onDown);
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
        viewport.addEventListener('wheel', onWheel, { passive: false });
        zoomInput.addEventListener('input', onZoom);

        $('#profileCropCancel, #profileCropClose').on('click.crop', () => cleanup(null));
        $('#profileCropSave').on('click.crop', () => {
            clampOffsets();
            const scale = baseScale * zoom;
            const drawW = bitmap.width * scale;
            const drawH = bitmap.height * scale;
            const srcX = ((drawW - size) / 2 - tx) / scale;
            const srcY = ((drawH - size) / 2 - ty) / scale;
            const srcSize = size / scale;
            const out = document.createElement('canvas');
            out.width = 640;
            out.height = 640;
            const outCtx = out.getContext('2d');
            outCtx.fillStyle = '#ffffff';
            outCtx.fillRect(0, 0, 640, 640);
            outCtx.drawImage(bitmap, srcX, srcY, srcSize, srcSize, 0, 0, 640, 640);
            out.toBlob(blob => cleanup(blob || null), 'image/jpeg', 0.82);
        });
    });
}

const MAX_IMAGE_UPLOAD_BYTES = 20 * 1024 * 1024;
function imageTooLargeMessage() {
    const translations = getLanguagePack().apiErrors || {};
    return translations['Image is too large'] || 'Image is too large';
}
function isOversizedImageFile(file) {
    return !!(file && typeof file.size === 'number' && file.size > MAX_IMAGE_UPLOAD_BYTES);
}

async function changeProfilePhoto(file, remove = false) {
    if (profilePhotoBusy || (!file && !remove)) return;
    profilePhotoBusy = true;
    const version = authStateVersion;
    $('#profilePhotoChoose, #profilePhotoCamera, #profilePhotoRemove').prop('disabled', true);
    clearProfileFeedback();
    try {
        let response;
        if (remove) response = await apiCall('DELETE', '/profile/photo');
        else {
            if (!/^image\/(jpeg|png|webp)$/.test(file.type) || isOversizedImageFile(file)) throw new Error(isOversizedImageFile(file) ? imageTooLargeMessage() : 'Invalid photo');
            if (currentProfilePhoto && !(await showStyledConfirm(mainText('profilePhotoReplaceConfirm'), mainText('profilePhoto'), mainText('confirm')))) return;
            const blob = await cropProfilePhoto(file);
            if (!blob) return;
            const form = new FormData();
            form.append('image', blob, 'profile.jpg');
            response = await apiUpload('POST', '/profile/photo', form);
        }
        if (version !== authStateVersion) return;
        currentProfilePhoto = safeProfilePhoto(response.profile_image_path);
        renderProfilePhoto();
        if (currentGroupId) loadMembers();
        $('#profileMessage').text(mainText('profilePhotoSaved')).removeClass('hidden');
    } catch (error) {
        if (version === authStateVersion) $('#profileError').text(mainText('profilePhotoFailed')).removeClass('hidden');
    } finally {
        profilePhotoBusy = false;
        $('#profilePhotoChoose, #profilePhotoCamera, #profilePhotoRemove').prop('disabled', false);
    }
}

$('#profilePhotoChoose').on('click', () => $('#profilePhotoInput').val('').trigger('click'));
$('#profilePhotoCamera').on('click', () => $('#profileCameraInput').val('').trigger('click'));
$('#profilePhotoInput, #profileCameraInput').on('change', function () { changeProfilePhoto(this.files?.[0]); });
$('#profilePhotoRemove').on('click', async () => {
    if (!(await showStyledConfirm(mainText('profilePhotoRemoveConfirm'), mainText('profilePhotoRemove'), mainText('profilePhotoRemove')))) return;
    changeProfilePhoto(null, true);
});
$('#profilePhotoPreview').on('click', function () {
    if (currentProfilePhoto) { showImagePreview(currentProfilePhoto, currentUsername, this); $('#imagePreviewImage').attr('alt', mainText('profilePhoto')); }
    else $('#profilePhotoEdit').trigger('click');
});
$('#profilePhotoEdit').on('click', function () {
    const expanded = $(this).attr('aria-expanded') !== 'true';
    $(this).attr('aria-expanded', String(expanded));
    $('#profilePhotoActions').toggleClass('hidden', !expanded);
});
$('#profileNameEdit').on('click', function () {
    $('#profileNameFields').removeClass('hidden');
    $(this).attr('aria-expanded', 'true');
    $('#profileUsername').val(currentUsername).trigger('focus').trigger('select');
});
$('#profileLanguage').on('click', function () { showLanguageModal(this); });
$('#btnOpenBrowserNotifications').on('click', function () {
    updateBrowserNotificationSettings();
    $('#profileModal').addClass('hidden');
    $('#browserNotificationsModal').removeClass('hidden');
    $('#browserNotificationsModalClose').trigger('focus');
});
$('#browserNotificationsModalClose').on('click', () => {
    $('#browserNotificationsModal').addClass('hidden');
    $('#profileModal').removeClass('hidden');
    $('#btnOpenBrowserNotifications').trigger('focus');
});
$('#browserNotificationsModal').on('click', function (e) {
    if (e.target === this) $('#browserNotificationsModalClose').trigger('click');
});
$('#profileLogout').on('click', () => $('#btnLogout').trigger('click'));

function showProfileModal(trigger) {
    profileReturnFocus = trigger || document.activeElement;
    clearProfileFeedback();
    resetProfilePasswordFlow();
    updateBrowserNotificationSettings();
    $('#profileUsername').val(currentUsername || '');
    $('#profileDisplayName').text(currentUsername);
    $('#profileNameFields, #profilePhotoActions').addClass('hidden');
    $('#profileNameEdit, #profilePhotoEdit').attr('aria-expanded', 'false');
    $('#profileModal').removeClass('hidden');
    $('body').addClass('profile-modal-open');
    renderProfilePhoto();
    setTimeout(() => $('#profileClose').trigger('focus'), 0);
}

function hideProfileModal() {
    const $modal = $('#profileModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;

    $modal.addClass('hidden');
    $('body').removeClass('profile-modal-open');
    resetProfilePasswordFlow();

    if (profileReturnFocus && document.contains(profileReturnFocus)) {
        profileReturnFocus.focus();
    }
    profileReturnFocus = null;
}

function saveProfileUsername() {
    clearProfileFeedback();
    const username = $('#profileUsername').val().trim();

    if (!username) {
        $('#profileUsername').attr('aria-invalid', 'true').trigger('focus');
        $('#profileError').text(uiText('message072')).removeClass('hidden');
        return;
    }
    if (Array.from(username).length > 50) {
        $('#profileUsername').attr('aria-invalid', 'true').trigger('focus');
        $('#profileError').text(uiText('message073')).removeClass('hidden');
        return;
    }
    if (/[\x00-\x1F\x7F]/u.test(username)) {
        $('#profileUsername').attr('aria-invalid', 'true').trigger('focus');
        $('#profileError').text(uiText('message074')).removeClass('hidden');
        return;
    }

    const $button = $('#btnSaveProfile').prop('disabled', true).text(uiText('message075'));
    apiCall('PATCH', '/profile/username', { username })
        .done(response => {
            currentUsername = String(response.username || username);
            $('#profileUsername').val(currentUsername);
            $('#profileNameFields').addClass('hidden');
            $('#profileNameEdit').attr('aria-expanded', 'false').trigger('focus');
            updateHomeProfileName();
            $('#profileMessage').text(uiText('message076')).removeClass('hidden');
            if (currentGroupId) loadMembers();
        })
        .fail(xhr => {
            $('#profileError').text(apiErr(xhr)).removeClass('hidden');
        })
        .always(() => $button.prop('disabled', false).text(uiText('message077')));
}

function showProfilePasswordModal() {
    $('#profileModal').addClass('hidden');
    $('#profilePasswordModal').removeClass('hidden');
    $('body').addClass('profile-modal-open');
}

function hideProfilePasswordModal() {
    const $modal = $('#profilePasswordModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;

    $modal.addClass('hidden');
    $('body').removeClass('profile-modal-open');
    resetProfilePasswordFlow();

    if (profileReturnFocus && document.contains(profileReturnFocus)) {
        profileReturnFocus.focus();
    }
    profileReturnFocus = null;
}

function requestProfilePasswordCode() {
    clearProfileFeedback();
    const isModalOpen = !$('#profilePasswordModal').hasClass('hidden');
    const showError = msg => $(isModalOpen ? '#profilePasswordModalError' : '#profilePasswordError').text(msg).removeClass('hidden');
    const send = () => {
        if (!currentUserEmail) {
            showError(uiText('message078'));
            return;
        }
        const $buttons = $('#btnStartProfilePasswordChange, #btnResendProfilePasswordCode').prop('disabled', true);
        $('#btnStartProfilePasswordChange').empty().append(tablerIcon('key'), document.createTextNode(uiText('message079')));
        apiCall('POST', '/auth/forgot-password', { email: currentUserEmail })
            .done(() => {
                profilePasswordResetToken = '';
                profilePasswordCodeSent = true;
                $('#profilePasswordNewFields').addClass('hidden');
                $('#profilePasswordVerification').removeClass('hidden');
                $('#profilePasswordEmailHint').text(uiText('message080', [maskEmail(currentUserEmail)], [maskEmail(currentUserEmail)]));
                $('#profilePasswordMessage').text(uiText('message081')).removeClass('hidden');
                showProfilePasswordModal();
                setTimeout(() => $('#profilePasswordCode').val('').trigger('focus'), 0);
            })
            .fail(xhr => showError(apiErr(xhr)))
            .always(() => {
                $buttons.prop('disabled', false);
                $('#btnStartProfilePasswordChange').empty().append(tablerIcon('key'), document.createTextNode(uiText('message071')));
            });
    };

    if (currentUserEmail) {
        send();
    } else {
        loadCurrentProfile().done(send).fail(() => {
            showError(uiText('message082'));
        });
    }
}

function verifyProfilePasswordCode() {
    clearProfileFeedback();
    const code = $('#profilePasswordCode').val().trim();
    if (!/^\d{6}$/.test(code)) {
        $('#profilePasswordCode').attr('aria-invalid', 'true').trigger('focus');
        $('#profilePasswordModalError').text(uiText('message083')).removeClass('hidden');
        return;
    }

    const $button = $('#btnVerifyProfilePasswordCode').prop('disabled', true).text(uiText('message084'));
    apiCall('POST', '/auth/verify-reset-code', { email: currentUserEmail, code })
        .done(response => {
            if (response.code_resent) {
                $('#profilePasswordCode').val('').trigger('focus');
                $('#profilePasswordMessage').text(response.message || uiText('message141')).removeClass('hidden');
                return;
            }
            profilePasswordResetToken = String(response.reset_token || '');
            if (!profilePasswordResetToken) {
                $('#profilePasswordModalError').text(uiText('message085')).removeClass('hidden');
                return;
            }
            $('#profilePasswordVerification').addClass('hidden');
            $('#profilePasswordNewFields').removeClass('hidden');
            $('#profilePasswordNewMessage').text(uiText('message086')).removeClass('hidden');
            $('#profileNewPassword').trigger('focus');
        })
        .fail(xhr => $('#profilePasswordModalError').text(apiErr(xhr)).removeClass('hidden'))
        .always(() => $button.prop('disabled', false).text(uiText('message087')));
}

function confirmProfilePasswordChange() {
    clearProfileFeedback();
    const newPassword = $('#profileNewPassword').val();
    const confirmation = $('#profilePasswordConfirm').val();

    if (!profilePasswordResetToken) {
        $('#profilePasswordModalError').text(uiText('message088')).removeClass('hidden');
        return;
    }
    if (!newPassword || !confirmation) {
        $('#profilePasswordModalError').text(uiText('message089')).removeClass('hidden');
        return;
    }
    if (Array.from(newPassword).length < 8) {
        $('#profileNewPassword').attr('aria-invalid', 'true').trigger('focus');
        $('#profilePasswordModalError').text(uiText('message090')).removeClass('hidden');
        return;
    }
    if (Array.from(newPassword).length > 256) {
        $('#profileNewPassword').attr('aria-invalid', 'true').trigger('focus');
        $('#profilePasswordModalError').text(uiText('message091')).removeClass('hidden');
        return;
    }
    if (newPassword !== confirmation) {
        $('#profilePasswordConfirm').attr('aria-invalid', 'true').trigger('focus');
        $('#profilePasswordModalError').text(uiText('message092')).removeClass('hidden');
        return;
    }

    const $button = $('#btnConfirmProfilePasswordChange').prop('disabled', true).text(uiText('message075'));
    apiCall('POST', '/auth/reset-password', {
        email: currentUserEmail,
        reset_token: profilePasswordResetToken,
        password: newPassword,
        password_confirmation: confirmation
    })
        .done(() => {
            const loginEmail = currentUserEmail;
            $.ajax({url: API + '/auth/logout', method: 'POST'});
            clearOfflineUserStorage();
            clearToken();
            stopPoll();
            currentGroupId = null;
            currentGroupCanRename = false;
            currentUserEmail = '';
            profilePasswordResetToken = '';
            $('#profileModal, #profilePasswordModal').addClass('hidden');
            $('body').removeClass('profile-modal-open');
            $('#appHeader, #bottomNav').addClass('hidden');
            showScreen('screenAuth');
            $('#loginEmail').val(loginEmail || '');
            $('#loginPassword').val('');
            authErr(uiText('message093'));
        })
        .fail(xhr => $('#profilePasswordModalError').text(apiErr(xhr)).removeClass('hidden'))
        .always(() => $button.prop('disabled', false).text(uiText('message094')));
}

$('#profileClose').on('click', hideProfileModal);
$('#btnCancelProfile').on('click', () => { $('#profileNameFields').addClass('hidden'); $('#profileNameEdit').attr('aria-expanded', 'false').trigger('focus'); });
$('#profileModal').on('click', event => {
    if (event.target && event.target.id === 'profileModal') hideProfileModal();
});
$('#profilePasswordModalClose').on('click', hideProfilePasswordModal);
$('#profilePasswordModal').on('click', event => {
    if (event.target && event.target.id === 'profilePasswordModal') hideProfilePasswordModal();
});
$('#btnSaveProfile').on('click', saveProfileUsername);
$('#btnEnableBrowserNotifications').on('click', function () {
    const $button = $(this).prop('disabled', true);
    subscribeBrowserPush({ requestPermission: true })
        .then(result => updateBrowserNotificationSettings(result))
        .finally(() => {
            if (!('Notification' in window) || Notification.permission !== 'granted') $button.prop('disabled', false);
        });
});
$('#btnStartProfilePasswordChange, #btnResendProfilePasswordCode').on('click', requestProfilePasswordCode);
$('#btnVerifyProfilePasswordCode').on('click', verifyProfilePasswordCode);
$('#btnConfirmProfilePasswordChange').on('click', confirmProfilePasswordChange);
$('#btnDeleteMyAccount').on('click', async () => {
    const warning = uiText('message095');
    if (!(await showStyledConfirm(warning))) return;
    $('#profileError').text('').addClass('hidden');
    apiCall('POST', '/profile/delete-code')
        .done(() => {
            const promptText = currentLanguage === 'he'
                ? 'שלחנו קוד חד-פעמי בן 6 ספרות לאימייל שלך. הזן את הקוד לאישור מחיקת החשבון:'
                : 'We sent a 6-digit one-time code to your email. Enter the code to confirm account deletion:';
            const entered = window.prompt(promptText, '');
            const code = String(entered || '').replace(/\D+/g, '').slice(0, 6);
            if (!code) return;
            apiCall('POST', '/profile/delete', { code })
                .done(() => {
                    clearOfflineUserStorage();
                    clearToken();
                    stopPoll();
                    hideProfilePasswordModal();
                    hideProfileModal();
                    showScreen('screenAuth');
                    showStyledAlert(uiText('message096'), uiText('message097'), 'success');
                })
                .fail(xhr => $('#profileError').text(apiErr(xhr)).removeClass('hidden'));
        })
        .fail(xhr => $('#profileError').text(apiErr(xhr)).removeClass('hidden'));
});
$('#profilePasswordCode').on('input', clearProfileFeedback).on('keydown', event => {
    if (event.key === 'Enter') {
        event.preventDefault();
        verifyProfilePasswordCode();
    }
});
$('#profileNewPassword, #profilePasswordConfirm').on('input', clearProfileFeedback).on('keydown', event => {
    if (event.key === 'Enter') {
        event.preventDefault();
        confirmProfilePasswordChange();
    }
});
$('#profileUsername').on('input', clearProfileFeedback).on('keydown', event => {
    if (event.key === 'Enter') {
        event.preventDefault();
        saveProfileUsername();
    }
});

$('#imagePreviewClose').on('click', hideImagePreview);
$('#imagePreviewPrev').on('click', () => stepImagePreview(-1));
$('#imagePreviewNext').on('click', () => stepImagePreview(1));
$('#imagePreviewModal').on('click', event => {
    if (event.target && event.target.id === 'imagePreviewModal') hideImagePreview();
});
(() => {
    const modal = document.getElementById('imagePreviewModal');
    const img = document.getElementById('imagePreviewImage');
    if (!modal || !img) return;

    modal.addEventListener('wheel', event => {
        if (modal.classList.contains('hidden')) return;
        event.preventDefault();
        const factor = event.deltaY < 0 ? 1.18 : 1 / 1.18;
        setImagePreviewZoom(imagePreviewZoom * factor);
    }, { passive: false });

    let dragging = false;
    let dragStartX = 0;
    let dragStartY = 0;
    let panStartX = 0;
    let panStartY = 0;
    let pinchStartDist = 0;
    let pinchStartZoom = 1;

    const touchDist = touches => Math.hypot(
        touches[0].clientX - touches[1].clientX,
        touches[0].clientY - touches[1].clientY
    );

    img.addEventListener('dblclick', event => {
        event.preventDefault();
        setImagePreviewZoom(imagePreviewZoom > 1.05 ? 1 : 2.2);
    });

    img.addEventListener('mousedown', event => {
        if (imagePreviewZoom <= 1.01) return;
        event.preventDefault();
        dragging = true;
        dragStartX = event.clientX;
        dragStartY = event.clientY;
        panStartX = imagePreviewPanX;
        panStartY = imagePreviewPanY;
    });

    window.addEventListener('mousemove', event => {
        if (!dragging) return;
        imagePreviewPanX = panStartX + (event.clientX - dragStartX);
        imagePreviewPanY = panStartY + (event.clientY - dragStartY);
        setImagePreviewZoom(imagePreviewZoom);
    });

    window.addEventListener('mouseup', () => { dragging = false; });

    img.addEventListener('touchstart', event => {
        if (event.touches.length === 2) {
            event.preventDefault();
            dragging = false;
            pinchStartDist = touchDist(event.touches);
            pinchStartZoom = imagePreviewZoom;
        } else if (event.touches.length === 1 && imagePreviewZoom > 1.01) {
            dragging = true;
            dragStartX = event.touches[0].clientX;
            dragStartY = event.touches[0].clientY;
            panStartX = imagePreviewPanX;
            panStartY = imagePreviewPanY;
        }
    }, { passive: false });

    img.addEventListener('touchmove', event => {
        if (event.touches.length === 2 && pinchStartDist > 0) {
            event.preventDefault();
            setImagePreviewZoom(pinchStartZoom * (touchDist(event.touches) / pinchStartDist));
        } else if (event.touches.length === 1 && dragging && imagePreviewZoom > 1.01) {
            event.preventDefault();
            imagePreviewPanX = panStartX + (event.touches[0].clientX - dragStartX);
            imagePreviewPanY = panStartY + (event.touches[0].clientY - dragStartY);
            setImagePreviewZoom(imagePreviewZoom);
        }
    }, { passive: false });

    img.addEventListener('touchend', event => {
        if (event.touches.length < 2) pinchStartDist = 0;
        if (event.touches.length === 0) dragging = false;
    });
})();


function openReportModal(targetType, targetId, label, trigger) {
    reportContext = {
        targetType: String(targetType || ''),
        targetId: Number(targetId) || 0,
        label: String(label || '').trim()
    };
    if (!reportContext.targetId || !['item', 'comment', 'user'].includes(reportContext.targetType)) {
        reportContext = null;
        return;
    }

    reportReturnFocus = trigger || document.activeElement;
    const titleByType = {
        item: uiText('message098'),
        comment: uiText('message099'),
        user: uiText('message100')
    };
    $('#reportTitle').text(titleByType[reportContext.targetType]);
    $('#reportTarget').text(reportContext.label);
    $('#reportReason').val('').removeAttr('aria-invalid');
    $('#reportError').text('').addClass('hidden');
    $('#reportModal').removeClass('hidden');
    $('body').addClass('report-modal-open');
    setTimeout(() => $('#reportReason').trigger('focus'), 0);
}

function hideReportModal(restoreFocus = true) {
    const $modal = $('#reportModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    $('body').removeClass('report-modal-open');
    $('#reportError').text('').addClass('hidden');
    reportContext = null;
    if (restoreFocus && reportReturnFocus && document.contains(reportReturnFocus)) {
        reportReturnFocus.focus();
    }
    if (restoreFocus) reportReturnFocus = null;
}

function submitReport() {
    if (!reportContext) return;
    const reason = $('#reportReason').val().trim();
    if (!reason) {
        $('#reportReason').attr('aria-invalid', 'true').trigger('focus');
        $('#reportError').text(uiText('message101')).removeClass('hidden');
        return;
    }
    if (Array.from(reason).length > 500) {
        $('#reportReason').attr('aria-invalid', 'true').trigger('focus');
        $('#reportError').text(uiText('message102')).removeClass('hidden');
        return;
    }

    const context = {...reportContext};
    const $button = $('#btnSubmitReport').prop('disabled', true).text(uiText('message103'));
    apiCall('POST', '/reports', {
        target_type: context.targetType,
        target_id: context.targetId,
        reason
    })
        .done(() => {
            hideReportModal(false);
            reportReturnFocus = null;
            showStyledAlert(uiText('message104'), uiText('message105'), 'success');
        })
        .fail(xhr => $('#reportError').text(apiErr(xhr)).removeClass('hidden'))
        .always(() => $button.prop('disabled', false).text(uiText('message106')));
}

$('#reportClose, #btnCancelReport').on('click', () => hideReportModal());
$('#reportModal').on('click', event => {
    if (event.target && event.target.id === 'reportModal') hideReportModal();
});
$('#reportReason').on('input', function () {
    $(this).removeAttr('aria-invalid');
    $('#reportError').text('').addClass('hidden');
});
$('#btnSubmitReport').on('click', submitReport);

function renderCommentsModal(items) {
    const comments = Array.isArray(items) ? items : [];
    const $list = $('#commentsList').empty();
    $('#commentsStatus').addClass('hidden').text('');
    $('#commentsEmpty').toggleClass('hidden', comments.length > 0);

    comments.forEach(comment => {
        const username = String(comment.username || uiText('message107'));
        const body = String(comment.body || '');
        const timeValue = comment.created_ts || comment.created_at || '';
        const $reportButton = $('<button type="button" class="comments-entry-report">')
            .attr('aria-label', uiText('message108', [username], [username]))
            .append(tablerIcon('flag'))
            .on('click', function () {
                openReportModal('comment', comment.id, `${username}: ${body}`, this);
            });
        const $metaActions = $('<span class="comments-entry-meta-actions">').append(
            $('<span class="relative-time comments-entry-time">')
                .attr('data-time', timeValue)
                .text(relTime(timeValue)),
            $reportButton
        );
        if (Number(comment.can_delete)) {
            $metaActions.append(
                $('<button type="button" class="comments-entry-delete">')
                    .attr('aria-label', uiText('message109', [username], [username]))
                    .append(tablerIcon('trash'))
                    .on('click', () => deleteComment(comment.id, username))
            );
        }
        const $meta = $('<div class="comments-entry-meta">').append(
            $('<strong class="comments-entry-user">').text(username),
            $metaActions
        );
        $('<li class="comments-entry">').append(
            $meta,
            $('<p class="comments-entry-body">').text(body)
        ).appendTo($list);
    });

    refreshRelativeTimes();
}

async function deleteComment(commentId, username) {
    if (!commentsModalItemId || !commentId) return;
    if (!(await showStyledConfirm(uiText('message110', [username], [username])))) return;
    apiCall('DELETE', `/items/${commentsModalItemId}/comments?comment_id=${encodeURIComponent(commentId)}`)
        .done(() => {
            loadCommentsModal();
            loadItems();
            if (!$('#screenGroupAdmin').hasClass('hidden')) loadGroupManagement();
        })
        .fail(xhr => $('#commentsStatus').text(apiErr(xhr)).removeClass('hidden'));
}

function loadCommentsModal() {
    if (!commentsModalItemId) return;

    $('#commentsList').empty();
    $('#commentsEmpty').addClass('hidden');
    $('#commentsStatus').text(uiText('message111')).removeClass('hidden');

    apiCall('GET', `/items/${commentsModalItemId}/comments`)
        .done(response => {
            if (response && response.server_now) syncServerClock(response.server_now);
            renderCommentsModal(response && Array.isArray(response.items) ? response.items : []);
        })
        .fail(xhr => {
            $('#commentsStatus').text(apiErr(xhr)).removeClass('hidden');
        });
}

function openCommentsModal(itemId, itemName, trigger) {
    commentsReturnFocus = trigger || document.activeElement;
    commentsModalItemId = Number(itemId) || null;
    commentsModalItemName = String(itemName || '').trim();
    if (!commentsModalItemId) return;

    $('#commentsTitle').text(commentsModalItemName ? uiText('message112', [commentsModalItemName], [commentsModalItemName]) : uiText('message113'));
    $('#commentsModal').removeClass('hidden');
    $('body').addClass('comments-modal-open');
    loadCommentsModal();
    $('#commentsClose').trigger('focus');
}

function hideCommentsModal() {
    const $modal = $('#commentsModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;

    $modal.addClass('hidden');
    $('body').removeClass('comments-modal-open');
    $('#commentsList').empty();
    $('#commentsStatus').addClass('hidden').text('');
    $('#commentsEmpty').addClass('hidden');
    commentsModalItemId = null;
    commentsModalItemName = '';

    if (commentsReturnFocus && document.contains(commentsReturnFocus)) {
        commentsReturnFocus.focus();
    }
    commentsReturnFocus = null;
}

$('#commentsClose').on('click', hideCommentsModal);
$('#commentsModal').on('click', event => {
    if (event.target && event.target.id === 'commentsModal') hideCommentsModal();
});
$('#btnAddCommentFromModal').on('click', function () {
    if (!commentsModalItemId) return;
    addComment(commentsModalItemId, commentsModalItemName || uiText('message114'), loadCommentsModal, this);
});

function openItemActionsModal(context, trigger) {
    itemActionsContext = context || null;
    if (!itemActionsContext || !itemActionsContext.id) return;

    itemActionsReturnFocus = trigger || document.activeElement;
    const name = String(itemActionsContext.name || '').trim();
    const commentCount = Math.max(0, Number(itemActionsContext.commentCount) || 0);
    $('#itemActionsTitle').text(name ? uiText('message115', [name], [name]) : uiText('message116'));
    const metaText = String(itemActionsContext.metaText || '').trim();
    $('#itemActionsMeta').text(metaText).toggleClass('hidden', !metaText);
    $('#itemActionCommentsText').text(commentCount > 0 ? uiText('message117') : uiText('message118'));
    $('#itemActionCommentsCount').text(commentCount).toggleClass('hidden', !itemActionsContext.showCommentCount);
    $('#itemActionImageText').text(itemActionsContext.hasImage ? uiText('message119') : uiText('message002'));
    $('#itemActionMoveText').text(itemActionsContext.isNotNeeded ? uiText('message120') : uiText('message121'));
    const isStaple = !!itemActionsContext.isStaple;
    $('#itemActionTypeText').text(itemTypeText(isStaple ? 'item_make_regular' : 'item_make_staple'));
    $('#btnItemActionDelete').toggleClass('hidden', !itemActionsContext.canDelete || (isStaple && !currentGroupCanRename));
    $('#btnItemActionStapleMenu').toggleClass('hidden', !isStaple);
    $('#stapleActionsModal, #stapleRepeatSettings').addClass('hidden');
    $('#itemActionsModal').removeClass('hidden');
    $('body').addClass('item-actions-modal-open');
    $('#itemActionsClose').trigger('focus');
}

function hideItemActionsModal(restoreFocus = true) {
    const $modal = $('#itemActionsModal');
    const $stapleModal = $('#stapleActionsModal');
    if (!$modal.length || ($modal.hasClass('hidden') && $stapleModal.hasClass('hidden'))) return;

    $modal.add($stapleModal).addClass('hidden');
    $('body').removeClass('item-actions-modal-open');
    if (restoreFocus && itemActionsReturnFocus && document.contains(itemActionsReturnFocus)) {
        itemActionsReturnFocus.focus();
    }
    if (restoreFocus) itemActionsReturnFocus = null;
    itemActionsContext = null;
}

$('#btnItemActionType').on('click', async function () {
    const context = itemActionsContext;
    if (!context) return;
    const label = itemTypeText(context.isStaple ? 'item_make_regular' : 'item_make_staple');
    hideItemActionsModal(false);
    if (!(await showStyledConfirm(itemTypeText('item_type_confirm'), label, label))) {
        openItemActionsModal(context, itemActionsReturnFocus);
        return;
    }
    apiCall('PATCH', `/items/${encodeURIComponent(context.id)}/type`, { is_staple: !context.isStaple })
        .done(() => loadItems())
        .fail(xhr => alert(apiErr(xhr)));
});

$('#itemActionsClose').on('click', () => hideItemActionsModal());
$('#itemActionsModal').on('click', event => {
    if (event.target && event.target.id === 'itemActionsModal') hideItemActionsModal();
});
function openStapleActionsModal() {
    if (!itemActionsContext?.isStaple) return;
    $('#itemActionsModal').addClass('hidden');
    $('#stapleRepeatSettings').addClass('hidden');
    $('#stapleActionsModal').removeClass('hidden');
    setTimeout(() => $('#stapleActionsBack').trigger('focus'), 0);
}

function returnToItemActionsModal() {
    if (!itemActionsContext) return;
    $('#stapleActionsModal').addClass('hidden');
    $('#itemActionsModal').removeClass('hidden');
    setTimeout(() => $('#btnItemActionStapleMenu').trigger('focus'), 0);
}

function hideStapleActionsModal(restoreFocus = true) {
    hideItemActionsModal(restoreFocus);
}

$('#stapleActionsBack').on('click', returnToItemActionsModal);
$('#stapleActionsModal').on('click', event => {
    if (event.target && event.target.id === 'stapleActionsModal') hideStapleActionsModal();
});
$('#btnItemActionMove').on('click', () => {
    const context = itemActionsContext;
    if (!context) return;
    hideItemActionsModal(false);
    itemActionsReturnFocus = null;
    moveItemBetweenLists(context.id, !context.isNotNeeded);
});
$('#btnItemActionComments').on('click', () => {
    const context = itemActionsContext;
    const returnFocus = itemActionsReturnFocus;
    if (!context) return;
    hideItemActionsModal(false);
    itemActionsReturnFocus = null;
    if (context.commentCount > 0) openCommentsModal(context.id, context.name, returnFocus);
    else addComment(context.id, context.actionName, null, returnFocus);
});
$('#btnItemActionImage').on('click', () => {
    const context = itemActionsContext;
    if (!context) return;
    hideItemActionsModal(false);
    itemActionsReturnFocus = null;
    pickItemImage(context.id, context.actionName);
});
$('#btnItemActionReport').on('click', () => {
    const context = itemActionsContext;
    const returnFocus = itemActionsReturnFocus;
    if (!context) return;
    hideItemActionsModal(false);
    itemActionsReturnFocus = null;
    openReportModal('item', context.id, context.actionName, returnFocus);
});
$('#btnItemActionDelete').on('click', () => {
    const context = itemActionsContext;
    if (!context || !context.canDelete) return;
    hideItemActionsModal(false);
    itemActionsReturnFocus = null;
    deleteItem(context.id, context.actionName);
});
$('#btnItemActionStapleInfo').on('click', () => {
    const context = itemActionsContext;
    if (!context || !context.isStaple) return;
    hideItemActionsModal(false);
    itemActionsReturnFocus = null;
    showStyledAlert(
        normalizeLanguage(currentLanguage) === 'he'
            ? 'מוצר ברזל נשאר ברשימה. אפשר לסמן אותו כנלקח, והוא יחזור לרשימת הקניות לאחר הזמן שנקבע בתזמון.'
            : 'A staple stays on the list. After it is marked taken, it returns to the shopping list after its scheduled interval.',
        uiText('message046')
    );
});
$('#btnItemActionStapleMenu').on('click', function () {
    openStapleActionsModal();
});
$('#btnItemActionStapleRepeat').on('click', () => {
    const context = itemActionsContext;
    if (!context || !context.isStaple) return;
    const every = Math.max(1, Number(context.stapleRepeatEvery) || 1);
    const unit = context.stapleRepeatUnit === 'weeks' ? 'weeks' : 'days';
    $('#stapleRepeatEvery').val(every);
    $('#stapleRepeatUnit').val(unit);
    $('#stapleRepeatSettings').removeClass('hidden');
    setTimeout(() => $('#stapleRepeatEvery').trigger('focus'), 0);
});
$('#stapleRepeatSettings').on('submit', function (event) {
    event.preventDefault();
    const context = itemActionsContext;
    const every = Number($('#stapleRepeatEvery').val());
    const unit = $('#stapleRepeatUnit').val();
    if (!context || !context.isStaple || !Number.isInteger(every) || every < 1 || every > 365 || !['days', 'weeks'].includes(unit) || (unit === 'weeks' && every > 52)) return;
    const $button = $('#btnSaveStapleRepeat').prop('disabled', true);
    apiCall('PATCH', `/items/${encodeURIComponent(context.id)}/staple-repeat`, { every, unit })
        .done(() => {
            hideItemActionsModal(false);
            itemActionsReturnFocus = null;
            loadItems();
        })
        .fail(xhr => alert(apiErr(xhr)))
        .always(() => $button.prop('disabled', false));
});

function closeMobileGroupMenu() {
    $('#bottomNav').removeClass('mobile-open');
    $('#groupMenuBackdrop').removeClass('open');
    $('body').removeClass('group-menu-open');
    $('#btnGroupMenu').attr('aria-expanded', 'false');
}

$('#btnGroupMenu').on('click', event => {
    event.stopPropagation();
    const willOpen = !$('#bottomNav').hasClass('mobile-open');
    $('#bottomNav').toggleClass('mobile-open', willOpen);
    $('#groupMenuBackdrop').toggleClass('open', willOpen);
    $('body').toggleClass('group-menu-open', willOpen);
    $('#btnGroupMenu').attr('aria-expanded', willOpen ? 'true' : 'false');
});
$('#groupMenuBackdrop').on('click', closeMobileGroupMenu);
$(document).on('click', event => {
    if (!$(event.target).closest('#bottomNav, #btnGroupMenu').length) closeMobileGroupMenu();
});
$(document).on('keydown', event => {
    if (event.key === 'Escape' && $('#bottomNav').hasClass('mobile-open')) {
        closeMobileGroupMenu();
        $('#btnGroupMenu').trigger('focus');
    }
});
$('#mobileMenuProfile').on('click', () => {
    closeMobileGroupMenu();
    $('#btnProfile').trigger('click');
});
$('#mobileMenuRename').on('click', () => {
    closeMobileGroupMenu();
    $('#btnRenameGroup').trigger('click');
});
$('#mobileMenuManage').on('click', () => {
    closeMobileGroupMenu();
    openGroupManagement();
});
$('#mobileMenuLeave').on('click', () => {
    closeMobileGroupMenu();
    $('#btnLeaveGroup').trigger('click');
});
$('#mobileMenuBack').on('click', () => {
    closeMobileGroupMenu();
    $('#btnBack').trigger('click');
});

// Keep the fixed composer directly above the bottom edge.
function syncFixedUiOffsets() {
    const addBar = document.getElementById('addItemForm');
    const header = document.getElementById('appHeader');
    const navHeight = 0;
    const addBarHeight = addBar && !addBar.closest('.screen')?.classList.contains('hidden')
        ? Math.ceil(addBar.getBoundingClientRect().height)
        : 0;
    const headerHeight = header && !header.classList.contains('hidden')
        ? Math.ceil(header.getBoundingClientRect().height)
        : 0;

    document.documentElement.style.setProperty('--bottom-nav-height', `${navHeight}px`);
    document.documentElement.style.setProperty('--add-bar-height', `${addBarHeight}px`);
    document.documentElement.style.setProperty('--app-header-height', `${headerHeight}px`);
}

if ('ResizeObserver' in window) {
    const fixedUiObserver = new ResizeObserver(() => syncFixedUiOffsets());
    const nav = document.getElementById('bottomNav');
    const addBar = document.getElementById('addItemForm');
    if (nav) fixedUiObserver.observe(nav);
    if (addBar) fixedUiObserver.observe(addBar);
}

$(window).on('resize orientationchange', syncFixedUiOffsets);
requestAnimationFrame(syncFixedUiOffsets);

// Authentication is held only in the HttpOnly session cookie. Keeping the
// returned token out of JavaScript storage limits its exposure to XSS.
function saveToken() {
    authStateVersion += 1;
    resetJoinExpiryNotices();
    hasAuthenticatedSession = true;
    currentUserId = null;
    currentUsername = '';
    currentUserEmail = '';
}
function getToken() {
    return '';
}
function clearToken() {
    authStateVersion += 1;
    currentProfilePhoto = '';
    autoOpenSingleGroup = true;
    renderProfilePhoto();
    hideProfileModal();
    hasAuthenticatedSession = false;
    resetJoinExpiryNotices();
    currentUserId = null;
    currentUsername = '';
    currentUserEmail = '';
    currentUserRole = 'user';
    currentAdminPath = '';
    shareLinkCache.clear();
    shareLinkRequests.clear();
    sessionStorage.removeItem(OFFLINE_ID_KEY);
}

function handleUnauthorized() {
    clearToken();
    stopPoll();
    currentGroupId = null;
    currentGroupCanRename = false;
    currentGroupName = '';
    notificationsPanelOpen = false;
    sessionStorage.removeItem('last_group');
    $('#appHeader, #bottomNav, #btnNotifications, #notifBadge, #notifPanel').addClass('hidden');
    $('#notifBadge').text('');
    showScreen('screenAuth');
    authErr(uiText('message123'));
}

// Screens
function showScreen(id) {
    $('.screen').addClass('hidden');
    $('#' + id).removeClass('hidden');
}

function setHeader(title, showBack, canRename = false) {
    $('#appHeader').removeClass('hidden').toggleClass('in-group', !!showBack);
    const $hdrTitle = $('#hdrTitle').text(title).toggleClass('is-clickable', !!showBack);
    if (showBack) {
        $hdrTitle.attr({ role: 'button', tabindex: '0', 'aria-label': uiText('back') });
    } else {
        $hdrTitle.removeAttr('role tabindex aria-label');
    }
    $('#btnBack').toggleClass('hidden', !showBack);
    $('#btnGroupMenu').toggleClass('hidden', !showBack);
    $('#btnProfile').removeClass('hidden');
    $('#btnAndroidApp').toggleClass('hidden', showBack || isStandaloneApp());
    $('#btnRenameGroup').toggleClass('hidden', !showBack || !canRename);
    $('#mobileMenuRename').toggleClass('hidden', !showBack || !canRename);
    if (!showBack) closeMobileGroupMenu();
    requestAnimationFrame(syncFixedUiOffsets);
}

$('#hdrTitle').on('click', () => {
    if (currentGroupId) $('#btnBack').trigger('click');
}).on('keydown', event => {
    if (currentGroupId && (event.key === 'Enter' || event.key === ' ')) {
        event.preventDefault();
        $('#btnBack').trigger('click');
    }
});

// Auth
const authFieldConfig = {
    loginEmail: { errorId: 'loginEmailError', label: uiText('message124') },
    loginPassword: { errorId: 'loginPasswordError', label: uiText('message125') },
    regUsername: { errorId: 'regUsernameError', label: uiText('message126') },
    regEmail: { errorId: 'regEmailError', label: uiText('message127') },
    regPassword: { errorId: 'regPasswordError', label: uiText('message125') },
    regPasswordConfirm: { errorId: 'regPasswordConfirmError', label: uiText('message128') }
};

function setAuthFieldError(inputId, message) {
    const config = authFieldConfig[inputId];
    if (!config) return;

    $('#' + inputId).attr('aria-invalid', 'true');
    $('#' + config.errorId).text(message).removeClass('hidden');
}

function clearAuthFieldError(inputId) {
    const config = authFieldConfig[inputId];
    if (!config) return;

    $('#' + inputId).removeAttr('aria-invalid');
    $('#' + config.errorId).text('').addClass('hidden');
}

function clearAuthFieldErrors() {
    Object.keys(authFieldConfig).forEach(clearAuthFieldError);
}

function focusFirstInvalid(fieldIds) {
    if (fieldIds.length) $('#' + fieldIds[0]).trigger('focus');
}

function validEmail(email) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
}

function unicodeLength(value) {
    return Array.from(value).length;
}

function missingFieldsMessage(labels) {
    return uiText('message129', [labels.join(', ')], [labels.join(', ')]);
}

function showAuthForm(formId) {
    $('#formLogin, #formRegister, #formForgotPassword, #formResetPassword, #formNewPassword').addClass('hidden');
    $('#' + formId).removeClass('hidden');
    clearAuthErr();
    clearAuthFieldErrors();
}

$('.password-visibility-toggle').on('click', function () {
    const input = document.getElementById(String($(this).data('password-toggle') || ''));
    if (!input) return;
    const shouldShow = input.type === 'password';
    input.type = shouldShow ? 'text' : 'password';
    $(this)
        .attr({
            'aria-label': passwordToggleLabel(shouldShow),
            'aria-pressed': String(shouldShow)
        })
        .empty()
        .append(tablerIcon('eye'));
});

function passwordToggleLabel(isVisible) {
    if (currentLanguage === 'he') return isVisible ? 'הסתר סיסמה' : 'הצג סיסמה';
    return isVisible ? 'Hide password' : 'Show password';
}

function updatePasswordToggleLabels() {
    $('.password-visibility-toggle').each(function () {
        const input = document.getElementById(String($(this).data('password-toggle') || ''));
        if (input) $(this).attr('aria-label', passwordToggleLabel(input.type === 'text'));
    });
}

const turnstileWidgets = {};
const turnstileTokenWaiters = {};
let turnstileSiteKeyRequest = null;
function turnstileSiteKey() {
    if (!turnstileSiteKeyRequest) {
        turnstileSiteKeyRequest = fetch(API + '/auth/turnstile-config', {credentials:'same-origin'})
            .then(response => response.ok ? response.json() : Promise.reject(new Error('Security verification is unavailable. Please refresh and try again.')))
            .then(data => String(data.site_key || ''))
            .catch(error => {
                turnstileSiteKeyRequest = null;
                throw error instanceof Error ? error : new Error('Security verification is unavailable. Please refresh and try again.');
            });
    }
    return turnstileSiteKeyRequest;
}
function waitForAuthTurnstileToken(slotId) {
    return new Promise((resolve, reject) => {
        turnstileTokenWaiters[slotId] = {resolve, reject};
    });
}
function resetAuthTurnstile(slotId) {
    const widgetId = turnstileWidgets[slotId];
    if (widgetId === undefined || !window.turnstile) return;
    const waiter = turnstileTokenWaiters[slotId];
    delete turnstileTokenWaiters[slotId];
    if (waiter) waiter.reject(new Error('Security verification was reset. Please try again.'));
    window.turnstile.reset(widgetId);
}
async function authTurnstileToken(slotId, action) {
    const siteKey = await turnstileSiteKey();
    for (let i = 0; i < 40 && !window.turnstile; i++) await new Promise(resolve => setTimeout(resolve, 100));
    if (!siteKey || !window.turnstile) throw new Error('Security verification is unavailable. Please refresh and try again.');
    if (turnstileWidgets[slotId] === undefined) {
        const tokenPromise = waitForAuthTurnstileToken(slotId);
        turnstileWidgets[slotId] = window.turnstile.render('#' + slotId, {
            sitekey:siteKey,
            action,
            theme:'auto',
            callback: token => {
                const waiter = turnstileTokenWaiters[slotId];
                delete turnstileTokenWaiters[slotId];
                if (waiter) waiter.resolve(token);
            },
            'error-callback': () => {
                const waiter = turnstileTokenWaiters[slotId];
                delete turnstileTokenWaiters[slotId];
                if (waiter) waiter.reject(new Error('Security verification is unavailable. Please refresh and try again.'));
            }
        });
        return tokenPromise;
    }
    const token = window.turnstile.getResponse(turnstileWidgets[slotId]);
    return token || waitForAuthTurnstileToken(slotId);
}

function clearResetFlow() {
    resetSessionToken = '';
    resetSessionEmail = '';
    sessionStorage.removeItem('cg_reset_token');
    sessionStorage.removeItem('cg_reset_email');
    $('#newPasswordHint').text('');
    $('#forgotEmail, #resetEmail, #resetCode, #newPassword, #newPasswordConfirm').val('');
}

$('#btnShowRegister').on('click', () => {
    clearResetFlow();
    showAuthForm('formRegister');
});
$('#btnShowLogin').on('click', () => {
    clearResetFlow();
    showAuthForm('formLogin');
});

$('#btnShowForgotPassword').on('click', () => {
    const loginIdentifier = $('#loginEmail').val().trim();
    const registrationEmail = $('#regEmail').val().trim();
    clearResetFlow();
    $('#forgotEmail').val(validEmail(loginIdentifier) ? loginIdentifier : registrationEmail);
    showAuthForm('formForgotPassword');
});

$('#btnBackToLoginFromForgot, #btnBackToLoginFromReset, #btnBackToLoginFromNewPassword').on('click', () => {
    clearResetFlow();
    showAuthForm('formLogin');
});

$('#formLogin input, #formRegister input, #formForgotPassword input, #formResetPassword input, #formNewPassword input').on('input', function () {
    clearAuthFieldError(this.id);
    clearAuthErr();
});

$('#formLogin').on('submit', async event => {
    event.preventDefault();
    clearAuthErr();
    clearAuthFieldErrors();

    const identifier = $('#loginEmail').val().trim();
    const password = $('#loginPassword').val();
    const missing = [];
    const invalidFields = [];

    if (!identifier) {
        missing.push(uiText('message124'));
        invalidFields.push('loginEmail');
        setAuthFieldError('loginEmail', uiText('message130'));
    }
    if (!password) {
        missing.push(uiText('message125'));
        invalidFields.push('loginPassword');
        setAuthFieldError('loginPassword', uiText('message131'));
    }
    if (missing.length) {
        authErr(missingFieldsMessage(missing));
        focusFirstInvalid(invalidFields);
        return;
    }
    if (unicodeLength(identifier) > 254 || /[\x00-\x1F\x7F]/u.test(identifier)) {
        setAuthFieldError('loginEmail', uiText('message132'));
        authErr(uiText('message132'));
        focusFirstInvalid(['loginEmail']);
        return;
    }

    let turnstileToken; try { turnstileToken = await authTurnstileToken('turnstileLogin', 'login'); } catch (error) { authErr(error?.message || 'Security verification is unavailable. Please refresh and try again.'); return; }
    const $button = $('#btnLogin').prop('disabled', true);
    apiCall('POST', '/auth/login', { identifier, password, turnstile_token:turnstileToken })
        .done(res => {
            resetAuthTurnstile('turnstileLogin');
            saveToken();
            currentUserRole = String(res.role || 'user');
            currentAdminPath = currentUserRole === 'admin' ? String(res.admin_path || '') : '';
            updateAdminDashboardButton();
            applyMainLanguage();
            loadCurrentProfile()
                .done(() => {
                    scheduleAppUpdateNotice();
                    redeemPendingInvite() || loadGroups();
                });
        })
        .fail(xhr => {
            resetAuthTurnstile('turnstileLogin');
            authErr(apiErr(xhr));
        })
        .always(() => $button.prop('disabled', false));
});

$('#btnRegister').on('click', async () => {
    clearAuthErr();
    clearAuthFieldErrors();

    const username = $('#regUsername').val().trim();
    const email = $('#regEmail').val().trim().toLowerCase();
    const password = $('#regPassword').val();
    const passwordConfirmation = $('#regPasswordConfirm').val();
    const missing = [];
    const invalidFields = [];

    if (!username) {
        missing.push(uiText('message126'));
        invalidFields.push('regUsername');
        setAuthFieldError('regUsername', uiText('message072'));
    }
    if (!email) {
        missing.push(uiText('message127'));
        invalidFields.push('regEmail');
        setAuthFieldError('regEmail', uiText('message133'));
    }
    if (!password) {
        missing.push(uiText('message125'));
        invalidFields.push('regPassword');
        setAuthFieldError('regPassword', uiText('message131'));
    }
    if (!passwordConfirmation) {
        missing.push(uiText('message128'));
        invalidFields.push('regPasswordConfirm');
        setAuthFieldError('regPasswordConfirm', uiText('message134'));
    }

    if (missing.length) {
        authErr(missingFieldsMessage(missing));
        focusFirstInvalid(invalidFields);
        return;
    }

    if (unicodeLength(username) > 50) {
        setAuthFieldError('regUsername', uiText('message073'));
        authErr(uiText('message073'));
        focusFirstInvalid(['regUsername']);
        return;
    }
    if (/[\x00-\x1F\x7F]/u.test(username)) {
        setAuthFieldError('regUsername', uiText('message074'));
        authErr(uiText('message074'));
        focusFirstInvalid(['regUsername']);
        return;
    }
    if (email.length > 254) {
        setAuthFieldError('regEmail', uiText('message135'));
        authErr(uiText('message135'));
        focusFirstInvalid(['regEmail']);
        return;
    }
    if (!validEmail(email)) {
        setAuthFieldError('regEmail', uiText('message136'));
        authErr(uiText('message136'));
        focusFirstInvalid(['regEmail']);
        return;
    }
    if (unicodeLength(password) < 8) {
        setAuthFieldError('regPassword', uiText('message090'));
        authErr(uiText('message090'));
        focusFirstInvalid(['regPassword']);
        return;
    }
    if (unicodeLength(password) > 256) {
        setAuthFieldError('regPassword', uiText('message091'));
        authErr(uiText('message091'));
        focusFirstInvalid(['regPassword']);
        return;
    }
    if (password !== passwordConfirmation) {
        setAuthFieldError('regPasswordConfirm', uiText('message092'));
        authErr(uiText('message092'));
        focusFirstInvalid(['regPasswordConfirm']);
        return;
    }

    let turnstileToken; try { turnstileToken = await authTurnstileToken('turnstileRegister', 'register'); } catch (error) { authErr(error?.message || 'Security verification is unavailable. Please refresh and try again.'); return; }
    const $button = $('#btnRegister').prop('disabled', true).text(uiText('message137'));
    apiCall('POST', '/auth/register', {
        username,
        email,
        password,
        password_confirmation: passwordConfirmation,
        language: currentLanguage, turnstile_token: turnstileToken
    })
        .done(res => {
            resetAuthTurnstile('turnstileRegister');
            saveToken();
            $('#regUsername, #regEmail, #regPassword, #regPasswordConfirm').val('');
            applyMainLanguage();
            loadCurrentProfile()
                .done(() => {
                    scheduleAppUpdateNotice();
                    redeemPendingInvite() || loadGroups();
                });
        })
        .fail(xhr => {
            resetAuthTurnstile('turnstileRegister');
            authErr(apiErr(xhr));
        })
        .always(() => $button.prop('disabled', false).text(uiText('message138')));
});

$('#btnSendResetCode').on('click', async () => {
    clearAuthErr();

    const email = $('#forgotEmail').val().trim().toLowerCase();
    if (!email) {
        authErr(uiText('message133'));
        return;
    }
    if (email.length > 254) {
        authErr(uiText('message135'));
        return;
    }
    if (!validEmail(email)) {
        authErr(uiText('message136'));
        return;
    }

    let turnstileToken; try { turnstileToken = await authTurnstileToken('turnstileForgot', 'forgot_password'); } catch (error) { authErr(error?.message || 'Security verification is unavailable. Please refresh and try again.'); return; }
    const $button = $('#btnSendResetCode').prop('disabled', true);
    apiCall('POST', '/auth/forgot-password', { email, turnstile_token:turnstileToken })
        .done(res => {
            resetAuthTurnstile('turnstileForgot');
            resetSessionEmail = email;
            sessionStorage.setItem('cg_reset_email', email);
            $('#resetEmail').val(email);
            $('#resetCode').val('');
            showAuthForm('formResetPassword');
            authErr(res.message || uiText('message139'));
        })
        .fail(xhr => {
            resetAuthTurnstile('turnstileForgot');
            authErr(apiErr(xhr));
        })
        .always(() => $button.prop('disabled', false));
});

$('#btnVerifyResetCode').on('click', () => {
    clearAuthErr();

    const email = $('#resetEmail').val().trim().toLowerCase();
    const code = $('#resetCode').val().trim();

    if (!email || !code) {
        authErr(uiText('message140'));
        return;
    }

    const $button = $('#btnVerifyResetCode').prop('disabled', true);
    apiCall('POST', '/auth/verify-reset-code', { email, code })
        .done(res => {
            if (res.code_resent) {
                $('#resetCode').val('').trigger('focus');
                authErr(res.message || uiText('message141'));
                return;
            }
            resetSessionToken = res.reset_token || '';
            resetSessionEmail = res.email || email;
            sessionStorage.setItem('cg_reset_token', resetSessionToken);
            sessionStorage.setItem('cg_reset_email', resetSessionEmail);
            $('#newPasswordHint').text(uiText('message142'));
            showAuthForm('formNewPassword');
            $('#newPassword').trigger('focus');
        })
        .fail(xhr => authErr(apiErr(xhr)))
        .always(() => $button.prop('disabled', false));
});

$('#btnResetPassword').on('click', () => {
    clearAuthErr();

    const email = $('#resetEmail').val().trim().toLowerCase() || resetSessionEmail;
    const resetToken = resetSessionToken || sessionStorage.getItem('cg_reset_token') || '';
    const password = $('#newPassword').val();
    const passwordConfirmation = $('#newPasswordConfirm').val();

    if (!email || !resetToken) {
        authErr(uiText('message143'));
        return;
    }
    if (!password || !passwordConfirmation) {
        authErr(uiText('message144'));
        return;
    }
    if (unicodeLength(password) < 8) {
        authErr(uiText('message090'));
        return;
    }
    if (password !== passwordConfirmation) {
        authErr(uiText('message092'));
        return;
    }

    const $button = $('#btnResetPassword').prop('disabled', true);
    apiCall('POST', '/auth/reset-password', {
        email,
        reset_token: resetToken,
        password,
        password_confirmation: passwordConfirmation
    })
        .done(res => {
            clearResetFlow();
            showAuthForm('formLogin');
            $('#loginEmail').val(email);
            $('#loginPassword').val('');
            authErr(res.message || uiText('message145'));
        })
        .fail(xhr => authErr(apiErr(xhr)))
        .always(() => $button.prop('disabled', false));
});

$('#btnLogout').on('click', async () => {
    closeMobileGroupMenu();
    if (readOfflineStore().queue.length && !(await showStyledConfirm(uiText('message146')))) return;
    clearOfflineUserStorage();
    $.ajax({url: API + '/auth/logout', method: 'POST'});
    clearToken();
    stopPoll();
    currentGroupId = null;
    currentGroupCanRename = false;
    currentUserRole = 'user';
    currentUserEmail = '';
    currentProfilePhoto = '';
    renderProfilePhoto();
    autoOpenSingleGroup = true;
    hideProfileModal();
    updateHomeProfileName();
    currentAdminPath = '';
    updateAdminDashboardButton();
    hideExistingItemSheet();
    updateMemberCount(0);
    sessionStorage.removeItem('last_group');
    $('#appHeader, #bottomNav, #btnNotifications, #notifBadge, #notifPanel').addClass('hidden');
    showScreen('screenAuth');
});

$('#btnGroupsLogout').on('click', () => $('#btnLogout').trigger('click'));

function authErr(message) {
    $('#authError').text(message).removeClass('hidden');
}
function clearAuthErr() {
    $('#authError').text('').addClass('hidden');
}

// Groups
function updateGroupActions() {
    $('#btnDeleteGroup').toggleClass('hidden', !currentGroupCanDelete);
    $('#btnLeaveGroup').toggleClass('hidden', currentGroupCanRename);
    $('#btnGroupManage, #mobileMenuManage, #mobileMenuRename').toggleClass('hidden', !currentGroupCanRename);
    $('#mobileMenuLeave').toggleClass('hidden', currentGroupCanRename);
}

function normalizeGroupsResponse(response) {
    if (Array.isArray(response)) return response;
    if (response && Array.isArray(response.groups)) return response.groups;
    if (response && typeof response === 'object') {
        const numericKeys = Object.keys(response).filter(key => /^\d+$/.test(key));
        if (numericKeys.length) return numericKeys.sort((a, b) => Number(a) - Number(b)).map(key => response[key]);
    }
    return null;
}

function loadGroups() {
    setHeader(uiText('message147'), false, false);
    $('#bottomNav').addClass('hidden');
    $('#btnNotifications').addClass('hidden');
    $('#notifBadge, #notifPanel').addClass('hidden');
    $('#notifBadge').text('');
    notificationsPanelOpen = false;
    $('#btnLeaveGroup, #btnDeleteGroup, #btnGroupManage, #mobileMenuManage, #mobileMenuLeave').addClass('hidden');
    showScreen('screenGroups');
    loadJoinExpiryNotices();

    apiCall('GET', '/groups')
        .done(response => {
            const groups = normalizeGroupsResponse(response);
            if (!groups) {
                $('#groupList').empty();
                alert(uiText('message148'));
                return;
            }
            if (autoOpenSingleGroup) {
                autoOpenSingleGroup = false;
                if (groups.length === 1) {
                    const group = groups[0];
                    showItems(group.id, group.name, group.can_rename, group.can_delete);
                    return;
                }
            }
            renderGroups(groups);
        })
        .fail(xhr => {
            if (xhr.status === 401 || xhr.status === 403) {
                clearToken();
                showScreen('screenAuth');
                $('#appHeader').addClass('hidden');
                return;
            }
            alert(apiErr(xhr));
        });
}

function renderGroups(groups) {
    cachedGroups = Array.isArray(groups) ? groups : [];
    const $list = $('#groupList').empty();
    if (!groups.length) {
        sessionStorage.removeItem('last_group');
        $list.append($('<li style="color:var(--text-2);font-size:14px;padding:8px 0">').text(uiText('message149')));
        checkRecipeAnnouncement();
        return;
    }

    groups.forEach(group => {
        const $open = $('<button class="group-open" type="button">')
            .attr('aria-label', uiText('message150', [group.name], [group.name]))
            .append(
                $('<div>').append(
                    $('<div class="group-name">').text(group.name),
                    $('<div class="group-id">').text(uiText('message151', [group.id], [group.id]))
                ),
                $('<span class="group-arrow" aria-hidden="true">').append(tablerIcon('arrow-back-up'))
            )
            .on('click', () => showItems(group.id, group.name, !!group.can_rename, !!group.can_delete));

        const $actions = $('<div class="group-row-actions">');
        if (group.can_delete) {
            $('<button class="group-delete-inline" type="button">')
                .attr('aria-label', uiText('message152', [group.name], [group.name]))
                .append(tablerIcon('trash'))
                .on('click', async event => {
                    event.stopPropagation();
                    if (!(await showStyledConfirm(uiText('message153', [group.name], [group.name])))) return;
                    apiCall('DELETE', `/groups/${group.id}`)
                        .done(() => {
                            const saved = sessionStorage.getItem('last_group');
                            if (saved) {
                                try {
                                    if (Number(JSON.parse(saved).id) === Number(group.id)) sessionStorage.removeItem('last_group');
                                } catch (e) {
                                    sessionStorage.removeItem('last_group');
                                }
                            }
                            loadGroups();
                        })
                        .fail(xhr => alert(apiErr(xhr)));
                })
                .appendTo($actions);
        }

        $list.append($('<li class="group-item">').append($open, $actions));
    });
    openPendingRecipeShare();
    checkRecipeAnnouncement();
}

function recipeAnnouncementPlatformMessage() {
    const ua = navigator.userAgent || '';
    const isIos = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const isAndroid = /Android/i.test(ua);
    const standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    if (isIos) return recipeAnnouncementText('ios');
    if (isAndroid && !standalone) return recipeAnnouncementText('android');
    return '';
}

function showRecipeAnnouncement() {
    // Keep a local record as well as the server-side per-account record. This
    // prevents the announcement returning when its background API save fails.
    markNoticeSeen(RECIPE_ANNOUNCEMENT_KEY);
    recipeAnnouncementReturnFocus = document.activeElement;
    const platformMessage = recipeAnnouncementPlatformMessage();
    $('#recipeAnnouncementPlatform').text(platformMessage).toggleClass('hidden', !platformMessage);
    $('body').addClass('recipe-announcement-open');
    $('#recipeAnnouncementModal').removeClass('hidden');
    setTimeout(() => $('#recipeAnnouncementClose').trigger('focus'), 0);
}

function hideRecipeAnnouncement() {
    const $modal = $('#recipeAnnouncementModal');
    if ($modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    $('body').removeClass('recipe-announcement-open');
    if (recipeAnnouncementReturnFocus instanceof HTMLElement && document.contains(recipeAnnouncementReturnFocus)) recipeAnnouncementReturnFocus.focus();
    recipeAnnouncementReturnFocus = null;
    markNoticeSeen(RECIPE_ANNOUNCEMENT_KEY);
    apiCall('POST', '/profile/announcements', { announcement_id: 'recipe_import_launch_v1' });
}

function checkRecipeAnnouncement() {
    if (recipeAnnouncementChecked || !hasAuthenticatedSession || !$('#screenGroups').is(':visible')) return;
    if (hasSeenNotice(RECIPE_ANNOUNCEMENT_KEY)) return;
    const activeDialog = '#recipeImportModal, #uiAlertModal, #languageModal, #profileModal, #reportModal, #commentsModal, #itemActionsModal, #stapleActionsModal, #shareChoiceModal';
    if ($(activeDialog).filter(':not(.hidden)').length) return;
    recipeAnnouncementChecked = true;
    apiCall('GET', '/profile/announcements')
        .done(response => {
            if (!response.recipe_import_launch_v1_dismissed) showRecipeAnnouncement();
        })
        .fail(() => { recipeAnnouncementChecked = false; });
}

function pendingRecipeShareId() {
    return sessionStorage.getItem('pending_recipe_share') || '';
}

function activeRecipeImportId() {
    return sessionStorage.getItem('active_recipe_import') || '';
}

function dismissRecipeImportModal() {
    const importId = activeRecipeImportId();
    const shareId = pendingRecipeShareId();
    if (importId) sessionStorage.setItem('dismissed_recipe_import', importId);
    if (shareId) sessionStorage.setItem('dismissed_recipe_share', shareId);
    closeRecipeImportModal();
}

function showRecipeImportModal() {
    recipeImportReturnFocus = document.activeElement;
    $('.recipe-import-dismiss-action').removeClass('hidden');
    $('body').addClass('report-modal-open');
    $('#recipeImportModal').removeClass('hidden');
}

function closeRecipeImportModal() {
    clearInterval(recipeImportPollTimer);
    recipeImportPollTimer = null;
    resetRecipeImportProgress();
    recipeImportReviewData = null;
    $('#recipeImportModal').addClass('hidden');
    $('body').removeClass('report-modal-open');
    if (recipeImportReturnFocus instanceof HTMLElement) recipeImportReturnFocus.focus();
}

function resetRecipeImportProgress() {
    clearInterval(recipeImportProgressTimer);
    recipeImportProgressTimer = null;
    recipeImportStartedAt = 0;
    $('#recipeImportProgress').addClass('hidden');
    $('#recipeImportProgressBar').attr({ 'aria-valuenow': 0, 'aria-valuetext': '' }).find('span').css('width', '0%');
    $('#recipeImportProgressText').text('');
}

function showRecipeImportProgress() {
    if (!recipeImportStartedAt) recipeImportStartedAt = Date.now();
    const update = () => {
        const elapsedSeconds = Math.max(0, Math.floor((Date.now() - recipeImportStartedAt) / 1000));
        const percent = Math.min(92, 12 + Math.floor(elapsedSeconds * 1.2));
        let message = 'זמן משוער: עד דקה.';
        if (elapsedSeconds >= 60) message = 'העיבוד נמשך מעט יותר מהרגיל. הייבוא ממשיך גם ברקע.';
        else if (elapsedSeconds >= 25) message = 'מזהים את מרכיבי המתכון. נותרו בדרך כלל כמה שניות.';
        $('#recipeImportProgress').removeClass('hidden');
        $('#recipeImportProgressBar').attr({ 'aria-valuenow': percent, 'aria-valuetext': message }).find('span').css('width', `${percent}%`);
        $('#recipeImportProgressText').text(message);
    };
    update();
    if (!recipeImportProgressTimer) recipeImportProgressTimer = setInterval(update, 1000);
}

function recipeImportResponseError(xhr) {
    const response = xhr.responseJSON || (() => {
        try { return JSON.parse(xhr.responseText); } catch (error) { return {}; }
    })();
    return String(response.error || response.message || '').trim();
}

function recipeImportRequestError(xhr) {
    const message = recipeImportResponseError(xhr);
    if ('he' !== currentLanguage) return apiErr(xhr);
    const messages = {
        'Another recipe import is still processing': 'כבר יש ייבוא מתכון בתהליך. אפשר להמתין לסיומו או לחזור לאפליקציה.',
        'Recipe import is not configured': 'ייבוא מתכונים עדיין לא הוגדר בשרת.',
        'Monthly recipe import budget reached': 'תקציב ייבוא המתכונים החודשי נוצל.',
        'Daily recipe import quota reached': 'הגעתם למכסת ייבוא המתכונים היומית.',
        'Shared recipe expired or was already used': 'קישור המתכון פג תוקף או שכבר נעשה בו שימוש.',
        recipe_url_http_403: 'אתר המתכון חסם גישה אוטומטית. נסו לשתף את טקסט המרכיבים במקום קישור.',
        recipe_url_fetch_failed: 'לא ניתן להתחבר לאתר המתכון. נסו שוב או שתפו את טקסט המרכיבים.',
        recipe_url_unsupported_content: 'הקישור אינו מפנה לעמוד מתכון נתמך.',
        recipe_url_empty: 'לא נמצאו פרטי מתכון בקישור.',
        unsafe_recipe_url: 'קישור המתכון אינו בטוח לייבוא.',
        invalid_recipe_url: 'קישור המתכון אינו תקין.',
    };
    return messages[message] || apiErr(xhr);
}

function recipeImportFailureText(code) {
    if ('he' !== currentLanguage) return `Import failed: ${code}`;
    const messages = {
        queue_timeout: 'הייבוא המתין זמן רב מדי להתחלת העיבוד. אפשר לנסות שוב.',
        processing_timeout: 'העיבוד נמשך זמן רב מדי והופסק. אפשר לנסות שוב.',
        recipe_url_http_403: 'אתר המתכון חסם גישה אוטומטית. נסו לשתף את טקסט המרכיבים במקום קישור.',
        recipe_url_fetch_failed: 'לא ניתן להתחבר לאתר המתכון. נסו שוב או שתפו את טקסט המרכיבים.',
        no_usable_evidence: 'לא נמצאו מספיק פרטי מתכון לעיבוד.',
        no_ingredients_found: 'לא נמצאו מרכיבים במתכון שנשלח. נסו לשתף קישור מלא לעמוד המתכון או את טקסט המרכיבים.',
        openai_request_failed: 'שירות ניתוח המתכונים לא החזיר תוצאה. נסו שוב מאוחר יותר.',
        invalid_model_output: 'לא ניתן היה לאמת את תוצאת ניתוח המתכון. נסו מקור אחר.',
    };
    return messages[code] || `פרטי תקלה: ${code}`;
}

function showRecipeShareError(code) {
    if (!code) return;
    const messages = {
        recipe_url_http_403: 'אתר המתכון חסם גישה אוטומטית. נסו לשתף את טקסט המרכיבים במקום קישור.',
        recipe_url_fetch_failed: 'לא ניתן להתחבר לאתר המתכון. נסו שוב או שתפו את טקסט המרכיבים.',
        recipe_url_unsupported_content: 'הקישור אינו מפנה לעמוד מתכון נתמך.',
        recipe_url_empty: 'לא נמצאו פרטי מתכון בקישור.',
        unsafe_recipe_url: 'קישור המתכון אינו בטוח לייבוא.',
        invalid_recipe_url: 'קישור המתכון אינו תקין.',
        recipe_url_dns_failed: 'לא ניתן למצוא את אתר המתכון.',
    };
    showStyledAlert('לא ניתן לייבא את הקישור', messages[code] || 'לא ניתן לקרוא את הקישור שנשלח. נסו לשתף את טקסט המרכיבים.');
}

function openPendingRecipeShare() {
    const shareId = pendingRecipeShareId();
    if (!shareId) {
        const importId = activeRecipeImportId();
        if (importId && sessionStorage.getItem('dismissed_recipe_import') !== importId) {
            $('#recipeImportTitle').text('ייבוא מתכון');
            $('#recipeImportStatus').text('בודקים את מצב ייבוא המתכון…');
            $('#recipeImportGroupStep, #recipeImportReviewStep').addClass('hidden');
            showRecipeImportModal();
            pollRecipeImport();
        }
        return;
    }
    if (sessionStorage.getItem('dismissed_recipe_share') === shareId) return;
    if (!cachedGroups.length) return;
    resetRecipeImportProgress();
    const onlyGroup = cachedGroups.length === 1 ? cachedGroups[0] : null;
    recipeImportGroupId = Number(onlyGroup ? onlyGroup.id : 0);
    $('#recipeImportTitle').text('ייבוא מתכון');
    $('#recipeImportStatus').text(onlyGroup ? 'המתכון נשלח לעיבוד…' : 'בחרו את הקבוצה שאליה ייובאו המרכיבים.');
    $('#recipeImportError').text('').addClass('hidden');
    $('#recipeImportGroupStep, #recipeImportReviewStep').addClass('hidden');
    const $select = $('#recipeImportGroup').empty();
    cachedGroups.forEach(group => $select.append($('<option>').val(String(group.id)).text(group.name)));
    if (recipeImportGroupId) $select.val(String(recipeImportGroupId));

    if (onlyGroup) {
        showRecipeImportModal();
        startPendingRecipeImport(recipeImportGroupId);
        return;
    }

    $('#recipeImportGroupStep').removeClass('hidden');
    showRecipeImportModal();
    setTimeout(() => $('#recipeImportGroup').trigger('focus'), 0);
}

function startPendingRecipeImport(preselectedGroupId = 0) {
    const shareId = pendingRecipeShareId();
    const groupId = Number(preselectedGroupId || $('#recipeImportGroup').val());
    if (!shareId || !groupId) return;
    $('#btnStartRecipeImport').prop('disabled', true);
    $('#recipeImportStatus').text('המתכון נשלח לעיבוד…');
    showRecipeImportProgress();
    apiCall('POST', '/recipe-imports', { group_id: groupId, share_id: shareId })
        .done(response => {
            sessionStorage.removeItem('pending_recipe_share');
            sessionStorage.removeItem('dismissed_recipe_share');
            sessionStorage.setItem('active_recipe_import', String(response.id));
            sessionStorage.removeItem('dismissed_recipe_import');
            recipeImportGroupId = groupId;
            $('#recipeImportGroupStep').addClass('hidden');
            pollRecipeImport();
        })
        .fail(xhr => {
            resetRecipeImportProgress();
            $('#recipeImportStatus').text('לא ניתן להתחיל את ייבוא המתכון.');
            $('#recipeImportError').text(recipeImportRequestError(xhr)).removeClass('hidden');
        })
        .always(() => $('#btnStartRecipeImport').prop('disabled', false));
}

function pollRecipeImport() {
    const importId = sessionStorage.getItem('active_recipe_import') || '';
    if (!importId) return;
    clearInterval(recipeImportPollTimer);
    const check = () => {
        if (recipeImportPollInFlight) return;
        recipeImportPollInFlight = true;
        apiCall('GET', `/recipe-imports/${encodeURIComponent(importId)}`)
        .done(recipeImport => {
            if (recipeImport.state === 'ready') {
                clearInterval(recipeImportPollTimer);
                recipeImportPollTimer = null;
                resetRecipeImportProgress();
                renderRecipeImportReview(recipeImport);
            } else if (recipeImport.state === 'failed') {
                clearInterval(recipeImportPollTimer);
                recipeImportPollTimer = null;
                resetRecipeImportProgress();
                sessionStorage.removeItem('active_recipe_import');
                sessionStorage.removeItem('dismissed_recipe_import');
                $('#recipeImportStatus').text('לא ניתן היה לעבד את המתכון. נסו לשתף מקור אחר.');
                if (recipeImport.failure_code) $('#recipeImportError').text(recipeImportFailureText(recipeImport.failure_code)).removeClass('hidden');
            } else {
                showRecipeImportProgress();
                $('#recipeImportStatus').text('מומלץ להשאיר את המסך פתוח. הייבוא ימשיך גם אם יוצאים מהאפליקציה.');
            }
        })
        .fail(xhr => {
            if (xhr.status === 404 || xhr.status === 410) {
                clearInterval(recipeImportPollTimer);
                recipeImportPollTimer = null;
                resetRecipeImportProgress();
                sessionStorage.removeItem('active_recipe_import');
                sessionStorage.removeItem('dismissed_recipe_import');
            }
            if (isConnectionFailure(xhr)) {
                $('#recipeImportStatus').text('הייבוא ממשיך ברקע. נבדוק שוב כשהחיבור יחזור.');
                $('#recipeImportError').text('').addClass('hidden');
                return;
            }
            $('#recipeImportStatus').text('לא ניתן לבדוק את מצב הייבוא.');
            $('#recipeImportError').text(recipeImportRequestError(xhr)).removeClass('hidden');
        })
        .always(() => { recipeImportPollInFlight = false; });
    };
    check();
    recipeImportPollTimer = setInterval(check, 3500);
}

function resumeRecipeImportPolling() {
    const importId = activeRecipeImportId();
    if (!importId || sessionStorage.getItem('dismissed_recipe_import') === importId || document.hidden || !navigator.onLine || !hasAuthenticatedSession) return;
    pollRecipeImport();
}

function renderRecipeImportReview(recipeImport) {
    resetRecipeImportProgress();
    recipeImportReviewData = recipeImport;
    recipeImportGroupId = Number(recipeImport.group_id || recipeImportGroupId);
    const ingredients = Array.isArray(recipeImport.result?.ingredients) ? recipeImport.result.ingredients : [];
    $('#recipeImportTitle').text('בדיקת מרכיבי המתכון');
    $('#recipeImportStatus').text('אשרו את המרכיבים שברצונכם להוסיף לרשימה.');
    $('#recipeImportReviewRows').empty();
    $('#recipeImportError').text('').addClass('hidden');
    $('#btnConfirmRecipeImport').prop('disabled', false);
    $('.recipe-import-dismiss-action').addClass('hidden');
    $('#recipeImportReviewStep').removeClass('hidden');
    if (!ingredients.length) {
        $('#recipeImportStatus').text('לא נמצאו מרכיבים שניתן להוסיף לרשימה.');
        $('#recipeImportError').text('נסו לשתף קישור מלא לעמוד המתכון או את טקסט המרכיבים.').removeClass('hidden');
        $('#btnConfirmRecipeImport').prop('disabled', true);
        return;
    }
    apiCall('GET', `/items?group_id=${encodeURIComponent(recipeImportGroupId)}`).done(list => {
        const existing = new Set((list.items || []).map(item => String(item.name || '').trim().toLocaleLowerCase()));
        ingredients.forEach((ingredient, index) => {
            const name = String(ingredient.name || '').trim();
            const translatedName = recipeImportDisplayName(String(recipeImport.id || ''), name);
            const duplicate = existing.has(translatedName.toLocaleLowerCase());
            const $row = $('<div class="recipe-import-row">').attr({'data-source-index': index, 'data-source-name': name});
            const $selection = $('<label class="recipe-import-selection">');
            $selection.append($('<input type="checkbox" class="recipe-import-selected">').prop('checked', !ingredient.needs_review).attr('aria-label', `הוסף ${name}`));
            $selection.append($('<span aria-hidden="true">✓</span>'));
            const $details = $('<div class="recipe-import-details">');
            const $name = $('<input type="text" class="recipe-import-name" maxlength="200">').val(translatedName).attr('aria-label', 'שם מוצר');
            const $quantity = $('<input type="number" class="recipe-import-quantity" min="1" max="999">').val(Math.max(1, Number(ingredient.purchase_quantity) || 1)).attr('aria-label', 'כמות');
            $details.append($('<label class="recipe-import-name-field"><span>מוצר</span></label>').append($name));
            $details.append($('<label class="recipe-import-quantity-field"><span>כמות</span></label>').append($quantity));
            if (ingredient.needs_review) $details.append($('<p class="recipe-import-review-notice" role="status">').text('מומלץ לבדוק את התרגום או את הכמות לפני ההוספה.'));
            $row.append($selection, $details);
            if (duplicate) {
                $row.append($('<label class="recipe-import-duplicate"><span>כבר קיים ברשימה</span><select aria-label="טיפול בכפילות"><option value="">בחרו פעולה</option><option value="keep">השאירו את הקיים</option><option value="increase">הגדילו כמות</option><option value="replace">החליפו כמות</option></select></label>'));
            }
            $('#recipeImportReviewRows').append($row);
        });
        requestRecipeImportTranslations(recipeImport, ingredients);
    }).fail(xhr => $('#recipeImportError').text(apiErr(xhr)).removeClass('hidden'));
}

function recipeImportTranslationCacheKey(importId, language) {
    return `recipe_import_translation_${importId}_${language}`;
}

function recipeImportTranslationCache(importId, language = currentLanguage) {
    try { return JSON.parse(localStorage.getItem(recipeImportTranslationCacheKey(importId, language)) || '{}') || {}; } catch (error) { return {}; }
}

function recipeImportDisplayName(importId, sourceName) {
    if ('he' === currentLanguage) return sourceName;
    const manual = window.SharedCartRecipeIngredientTranslations?.[currentLanguage]?.[sourceName];
    return manual || recipeImportTranslationCache(importId)[sourceName] || sourceName;
}

function requestRecipeImportTranslations(recipeImport, ingredients) {
    const importId = String(recipeImport.id || '');
    if (!importId || 'he' === currentLanguage) return;
    const manual = window.SharedCartRecipeIngredientTranslations?.[currentLanguage] || {};
    const cached = recipeImportTranslationCache(importId);
    const names = [...new Set(ingredients.map(ingredient => String(ingredient.name || '').trim()).filter(name => name && !manual[name] && !cached[name]))];
    if (!names.length) return;
    apiCall('POST', `/recipe-imports/${encodeURIComponent(importId)}/translate`, { language: currentLanguage, names })
        .done(response => {
            const translations = response?.translations && typeof response.translations === 'object' ? response.translations : {};
            if (!Object.keys(translations).length) return;
            const next = { ...cached, ...translations };
            try { localStorage.setItem(recipeImportTranslationCacheKey(importId, currentLanguage), JSON.stringify(next)); } catch (error) {}
            $('#recipeImportReviewRows .recipe-import-row').each(function () {
                const $row = $(this);
                const sourceName = String($row.attr('data-source-name') || '');
                if (translations[sourceName]) $row.find('.recipe-import-name').val(translations[sourceName]);
            });
        });
}

function confirmRecipeImport() {
    const importId = sessionStorage.getItem('active_recipe_import') || '';
    if (!importId) return;
    const items = [];
    $('#recipeImportReviewRows .recipe-import-row').each(function () {
        const $row = $(this);
        items.push({
            source_index: Number($row.attr('data-source-index')),
            selected: $row.find('.recipe-import-selected').is(':checked'),
            name: $row.find('.recipe-import-name').val(),
            purchase_quantity: Number($row.find('.recipe-import-quantity').val()),
            duplicate_decision: $row.find('.recipe-import-duplicate select').val() || ''
        });
    });
    $('#btnConfirmRecipeImport').prop('disabled', true);
    apiCall('POST', `/recipe-imports/${encodeURIComponent(importId)}/confirm`, { items })
        .done(() => {
            sessionStorage.removeItem('active_recipe_import');
            sessionStorage.removeItem('dismissed_recipe_import');
            closeRecipeImportModal();
            const group = cachedGroups.find(entry => Number(entry.id) === recipeImportGroupId);
            if (group) showItems(group.id, group.name, !!group.can_rename, !!group.can_delete);
            else loadGroups();
        })
        .fail(xhr => $('#recipeImportError').text(apiErr(xhr)).removeClass('hidden'))
        .always(() => $('#btnConfirmRecipeImport').prop('disabled', false));
}

$('#recipeImportClose').on('click', dismissRecipeImportModal);
$('#btnDismissRecipeImport').on('click', dismissRecipeImportModal);
$('#btnStartRecipeImport').on('click', () => startPendingRecipeImport());
$('#btnConfirmRecipeImport').on('click', confirmRecipeImport);
$('#recipeAnnouncementClose, #recipeAnnouncementOk').on('click', hideRecipeAnnouncement);
$('#appUpdateClose').on('click', hideAppUpdateNotice);
$('#appUpdateModal').on('click', event => {
    if (event.target && event.target.id === 'appUpdateModal') hideAppUpdateNotice();
});
$('#browserNotificationNoticeClose, #btnDismissBrowserNotificationNotice').on('click', () => hideBrowserNotificationNotice());
$('#browserNotificationNotice').on('click', event => {
    if (event.target && event.target.id === 'browserNotificationNotice') hideBrowserNotificationNotice();
});
$('#btnOpenBrowserNotificationSettings').on('click', function () {
    const $button = $(this).prop('disabled', true);
    hideBrowserNotificationNotice(false);
    subscribeBrowserPush({ requestPermission: true })
        .then(result => {
            updateBrowserNotificationSettings(result);
            if (result === 'denied') showProfileModal(this);
        })
        .finally(() => $button.prop('disabled', false));
});
$('#btnInstallApp').on('click', async function () {
    hideAppUpdateNotice();
    if (!deferredInstallPrompt) {
        return;
    }
    const button = $(this).prop('disabled', true);
    try {
        deferredInstallPrompt.prompt();
        await deferredInstallPrompt.userChoice;
    } finally {
        deferredInstallPrompt = null;
        button.prop('disabled', false);
    }
});

let createGroupReturnFocus = null;

function hideCreateGroupModal(restoreFocus = true) {
    const $modal = $('#createGroupModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    $('#newGroupName').val('');
    setQuickStartStatus('');
    if ($('#joinQrModal, #kitchenCameraModal, #shareChoiceModal').filter(':not(.hidden)').length === 0) {
        $('body').removeClass('report-modal-open');
    }
    if (restoreFocus && createGroupReturnFocus && document.contains(createGroupReturnFocus)) createGroupReturnFocus.focus();
    createGroupReturnFocus = null;
}

function openCreateGroupModal(trigger) {
    createGroupReturnFocus = trigger || document.activeElement;
    $('#createGroupModal').removeClass('hidden');
    $('body').addClass('report-modal-open');
    setQuickStartStatus('');
    setTimeout(() => $('#newGroupName').trigger('focus'), 0);
}

$('#btnOpenCreateGroup').on('click', function () {
    openCreateGroupModal(this);
});
$('#createGroupClose').on('click', hideCreateGroupModal);
$('#createGroupModal').on('click', event => {
    if (event.target && event.target.id === 'createGroupModal') hideCreateGroupModal();
});
$('#newGroupName').on('keydown', event => {
    if (event.key === 'Enter') {
        event.preventDefault();
        $('#btnCreateGroup').trigger('click');
    }
});

$('#btnCreateGroup').on('click', () => {
    const name = $('#newGroupName').val().trim();
    if (!name) {
        $('#newGroupName').trigger('focus');
        return;
    }

    const $button = $('#btnCreateGroup');
    if ($button.prop('disabled')) return;
    $button.prop('disabled', true);
    apiCall('POST', '/groups', { name })
        .done(group => {
            hideCreateGroupModal(false);
            showItems(group.id, group.name, true, true);
            showShareBanner(group.id);
        })
        .fail(xhr => setQuickStartStatus(apiErr(xhr), true))
        .always(() => $button.prop('disabled', false));
});

function setQuickStartStatus(message, isError = false) {
    $('#quickStartStatus').text(message).toggleClass('is-error', isError);
}

function addQuickStartItems(groupId, items) {
    let request = $.Deferred().resolve().promise();
    items.forEach(name => {
        request = request.then(() => apiCall('POST', '/items', { group_id: groupId, name, quantity: 1, is_staple: false }));
    });
    return request;
}

$('.quick-start-template').on('click', function () {
    const template = getLanguagePack().quickStartTemplates?.[$(this).data('group-template')];
    if (!template) return;

    const name = template.name;
    const items = template.items;
    const $buttons = $('.quick-start-template').prop('disabled', true);
    setQuickStartStatus(uiText('message154'));

    apiCall('POST', '/groups', { name })
        .then(group => addQuickStartItems(group.id, items).then(() => group))
        .done(group => {
            setQuickStartStatus(uiText('message155'));
            hideCreateGroupModal(false);
            showItems(group.id, group.name, true, true);
            showShareBanner(group.id);
        })
        .fail(xhr => setQuickStartStatus(apiErr(xhr), true))
        .always(() => $buttons.prop('disabled', false));
});

$('#btnJoinGroup').on('click', () => {
    joinFromInviteValue($('#joinInviteLink').val(), () => $('#joinInviteLink').val(''));
});

function joinFromInviteValue(value, onSuccess) {
    const raw = String(value || '').trim();
    if (!raw) return false;
    let token = raw;
    try {
        const url = new URL(raw);
        token = url.searchParams.get('t') || raw;
    } catch (e) {
        // The input may be a token instead of a complete URL.
    }

    if (!/^[0-9a-f]{64}$/i.test(token)) {
        alert(uiText('message156'));
        return false;
    }

    redeemInviteToken(token, onSuccess);
    return true;
}

function hideJoinQrScanner() {
    if (joinQrScanFrame) cancelAnimationFrame(joinQrScanFrame);
    joinQrScanFrame = null;
    if (joinQrCameraStream) joinQrCameraStream.getTracks().forEach(track => track.stop());
    joinQrCameraStream = null;
    const video = $('#joinQrVideo').get(0);
    if (video) video.srcObject = null;
    $('#joinQrModal').addClass('hidden');
    if ($('#kitchenCameraModal').hasClass('hidden') && $('#shareChoiceModal').hasClass('hidden')) $('body').removeClass('report-modal-open');
}

function openJoinQrScanner() {
    $('#joinQrModal').removeClass('hidden');
    $('body').addClass('report-modal-open');
    if (!window.isSecureContext) {
        $('#joinQrStatus').text(uiText('message157'));
        return;
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof window.jsQR !== 'function') {
        $('#joinQrStatus').text(uiText('message158'));
        return;
    }

    navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
        .then(stream => {
            joinQrCameraStream = stream;
            const video = $('#joinQrVideo').get(0);
            video.srcObject = stream;
            return video.play();
        })
        .then(() => {
            $('#joinQrStatus').text(uiText('message159'));
            let nativeDetector = null;
            if ('BarcodeDetector' in window) {
                try { nativeDetector = new BarcodeDetector({ formats: ['qr_code'] }); } catch (error) { nativeDetector = null; }
            }
            const scan = async () => {
                if (!joinQrCameraStream) return;
                const video = $('#joinQrVideo').get(0);
                const canvas = $('#joinQrCanvas').get(0);
                if (!video || !canvas || video.readyState < HTMLMediaElement.HAVE_CURRENT_DATA) {
                    joinQrScanFrame = requestAnimationFrame(scan);
                    return;
                }
                let value = '';
                try {
                    if (nativeDetector) {
                        const codes = await nativeDetector.detect(video);
                        value = codes && codes[0] ? String(codes[0].rawValue || '') : '';
                    }
                    if (!value) {
                        canvas.width = video.videoWidth;
                        canvas.height = video.videoHeight;
                        const context = canvas.getContext('2d', { willReadFrequently: true });
                        const image = context.getImageData(0, 0, canvas.width, canvas.height);
                        const code = window.jsQR(image.data, image.width, image.height, { inversionAttempts: 'attemptBoth' });
                        value = code ? String(code.data || '') : '';
                    }
                } catch (error) {
                    value = '';
                }
                if (!value || !joinFromInviteValue(value, () => $('#joinInviteLink').val(''))) {
                    joinQrScanFrame = requestAnimationFrame(scan);
                    return;
                }
                hideJoinQrScanner();
            };
            scan();
        })
        .catch(() => $('#joinQrStatus').text(uiText('message160')));
}

$('#btnScanJoinQr').on('click', openJoinQrScanner);
$('#joinQrClose').on('click', hideJoinQrScanner);
$('#joinQrModal').on('click', event => {
    if (event.target && event.target.id === 'joinQrModal') hideJoinQrScanner();
});

function showJoinPending(groupName) {
    stopPoll();
    $('#appHeader, #bottomNav, #btnNotifications').addClass('hidden');
    $('#joinPendingText').text(uiText('message161', [groupName || ''], [groupName || '']));
    showScreen('screenJoinPending');
}

function redeemInviteToken(token, onSuccess) {
    apiCall('POST', '/invite/join', { token })
        .done(group => {
            if (typeof onSuccess === 'function') onSuccess();
            if (group && group.status === 'pending') {
                showJoinPending(group.name);
                return;
            }
            showItems(group.id, group.name, !!group.can_rename, !!group.can_delete);
        })
        .fail(xhr => alert(apiErr(xhr)));
}

$('#btnPendingBack').on('click', loadGroups);

$('#btnDeleteGroup').on('click', async () => {
    if (!currentGroupId || !currentGroupCanDelete) return;
    if (!(await showStyledConfirm(uiText('message162')))) return;

    apiCall('DELETE', `/groups/${currentGroupId}`)
        .done(() => {
            currentGroupId = null;
            currentGroupCanRename = false;
            currentGroupCanDelete = false;
            hideExistingItemSheet();
            sessionStorage.removeItem('last_group');
            $('#appHeader, #bottomNav').addClass('hidden');
            showScreen('screenGroups');
            loadGroups();
        })
        .fail(xhr => alert(apiErr(xhr)));
});

$('#btnLeaveGroup').on('click', async () => {
    if (!currentGroupId || currentGroupCanRename) return;
    if (!(await showStyledConfirm(uiText('message163')))) return;

    apiCall('POST', `/groups/${currentGroupId}/leave`)
        .done(() => {
            currentGroupId = null;
            hideExistingItemSheet();
            sessionStorage.removeItem('last_group');
            $('#appHeader, #bottomNav').addClass('hidden');
            showScreen('screenGroups');
            loadGroups();
        })
        .fail(xhr => alert(apiErr(xhr)));
});

// Items
function showItems(groupId, groupName, canRename = false, canDelete = false) {
    currentGroupId = Number(groupId);
    currentGroupCanRename = !!canRename;
    currentGroupCanDelete = !!canDelete;
    currentGroupName = String(groupName || '').trim();
    currentItemListTab = 'shopping';
    cachedGroupItems = [];
    updateItemListTabs();
    $('#itemList').empty();
    hideExistingItemSheet();
    sessionStorage.setItem('last_group', JSON.stringify({
        id: currentGroupId,
        name: groupName,
        can_rename: currentGroupCanRename,
        can_delete: currentGroupCanDelete
    }));

    setHeader(groupName, true, currentGroupCanRename);
    updateGroupActions();
    showScreen('screenItems');
    $('.nav-btn').removeClass('active').removeAttr('aria-current');
    $('[data-tab="items"]').addClass('active').attr('aria-current', 'page');
    $('#bottomNav').removeClass('hidden');
    $('#btnNotifications').removeClass('hidden');
    $('#notifBadge').text('').addClass('hidden');
    notificationsPanelOpen = false;
    $('#notifPanel, #shareBanner').addClass('hidden');
    updateMemberCount(0);
    loadCachedGroup(currentGroupId);
    loadItems();
    if (navigator.onLine) {
        loadNotifications();
        loadMembers();
        prefetchShareLink(currentGroupId);
    }
    updateOfflineStatus();
    syncOfflineQueue();
    requestAnimationFrame(syncFixedUiOffsets);
    startPoll();
}

$('#btnBack').on('click', () => {
    autoOpenSingleGroup = false;
    stopPoll();
    currentGroupId = null;
    currentGroupCanRename = false;
    currentGroupName = '';
    hideExistingItemSheet();
    updateMemberCount(0);
    sessionStorage.removeItem('last_group');
    loadGroups();
});

$('#btnRenameGroup').on('click', () => {
    if (!currentGroupId || !currentGroupCanRename) return;

    const oldName = $('#hdrTitle').text();
    const name = prompt(uiText('message164'), oldName);
    if (name === null) return;

    const cleanName = name.trim();
    if (!cleanName || cleanName === oldName) return;

    apiCall('PATCH', `/groups/${currentGroupId}`, { name: cleanName })
        .done(group => {
            $('#hdrTitle').text(group.name);
            sessionStorage.setItem('last_group', JSON.stringify({
                id: currentGroupId,
                name: group.name,
                can_rename: true
            }));
        })
        .fail(xhr => alert(apiErr(xhr)));
});

$('#btnPickItemImage').on('click', () => $('#newItemImage').trigger('click'));

$('#btnRemoveNewItemImage').on('click', () => {
    $('#newItemImage').val('');
    pendingNewItemImage = null;
    renderNewItemImageButton(false);
});

$('#btnToggleAddOptions').on('click', function () {
    const $panel = $('#addBarExpanded');
    const willOpen = $panel.hasClass('hidden');
    $panel.toggleClass('hidden', !willOpen);
    $(this).attr('aria-expanded', willOpen ? 'true' : 'false').toggleClass('active', willOpen);
    syncFixedUiOffsets();
});

$('#newItemImage').on('change', function () {
    const file = this.files && this.files[0] ? this.files[0] : null;
    if (isOversizedImageFile(file)) {
        $(this).val('');
        pendingNewItemImage = null;
        renderNewItemImageButton(false);
        alert(imageTooLargeMessage());
        return;
    }
    pendingNewItemImage = file;
    renderNewItemImageButton(!!pendingNewItemImage);
});

$('#btnProfile, #btnHomeProfile').on('click', function () {
    closeMobileGroupMenu();
    showProfileModal(this);
});

$('#btnAdminDashboard').on('click', () => {
    if (currentUserRole !== 'admin') return;
    if (window.innerWidth < 900) {
        alert(uiText('message165'));
        return;
    }
    const openAdmin = () => {
        if (currentAdminPath) window.location.assign(currentAdminPath);
    };
    if (currentAdminPath) {
        openAdmin();
    } else {
        loadCurrentProfile().done(openAdmin);
    }
});

$('#btnGroupManage').on('click', openGroupManagement);

$(window).on('resize', updateAdminDashboardButton);

function loadItems() {
    if (!currentGroupId) return;
    const requestedGroupId = currentGroupId;
    const requestedUserId = currentUserId;
    const requestedAuthVersion = authStateVersion;
    const requestId = ++itemsLoadRequestId;

    apiCall('GET', `/items?group_id=${requestedGroupId}`)
        .done(response => {
            if (requestedGroupId !== currentGroupId || requestedUserId !== currentUserId || requestedAuthVersion !== authStateVersion || requestId !== itemsLoadRequestId) return;
            const items = Array.isArray(response) ? response : response.items;
            if (!Array.isArray(response) && response.server_now) syncServerClock(response.server_now);
            const suggestions = !Array.isArray(response) && Array.isArray(response.suggestions) ? response.suggestions : [];
            if (suggestions.length) renderSuggestions(suggestions);
            offlineLoadFailed = false;
            reconcileConfirmedAdds(requestedGroupId, items || []);
            cacheGroupItems(requestedGroupId, items || [], suggestions);
            renderItems(items || []);
            updateOfflineStatus();
        })
        .fail(xhr => {
            if (requestedGroupId !== currentGroupId || requestedUserId !== currentUserId || requestedAuthVersion !== authStateVersion || requestId !== itemsLoadRequestId) return;
            if (isConnectionFailure(xhr)) {
                offlineLoadFailed = true;
                if (!cachedGroupItems.length) loadCachedGroup(requestedGroupId);
                updateOfflineStatus();
                if (!cachedGroupItems.length && !currentPendingActions(requestedGroupId).length) {
                    $('#emptyState').removeClass('hidden').find('span').text(uiText('message166'));
                }
                return;
            }
            if (!cachedGroupItems.length) loadCachedGroup(requestedGroupId);
            updateOfflineStatus();
            if (!cachedGroupItems.length && !currentPendingActions(requestedGroupId).length) alert(apiErr(xhr));
        });
}

function renderSuggestions(suggestions) {
    const $list = $('#itemSuggestions').empty();
    Array.from(new Set((suggestions || []).map(value => String(value).trim()).filter(Boolean)))
        .slice(0, 12)
        .forEach(value => {
            $list.append($('<option>').attr('value', value));
        });
}

function setNewItemQty(nextQty) {
    const qty = Math.min(10, Math.max(1, parseInt(nextQty, 10) || 1));
    $('#newItemQty').val(qty);
    $('#newItemQtyValue').text(qty);
    $('#btnQtyDown').prop('disabled', qty <= 1);
    $('#btnQtyUp').prop('disabled', qty >= 10);
}

function resetNewItemComposer() {
    $('#newItemName').val('');
    setNewItemQty(1);
    $('#newItemImage').val('');
    $('#newItemStaple').prop('checked', false);
    pendingNewItemImage = null;
    renderNewItemImageButton(false);
}

// Both tabs display the same shared group dataset; only one is visible at a time.
function updateItemListTabs() {
    const isNotNeeded = currentItemListTab === 'not_needed';
    const effectiveItems = visibleItemsWithPending();
    $('#shoppingCount').text(effectiveItems.filter(item => !Number(item.is_not_needed)).length);
    $('#notNeededCount').text(effectiveItems.filter(item => !!Number(item.is_not_needed)).length);
    $('#itemListTabs .item-list-tab').each(function () {
        const selected = $(this).data('item-list') === currentItemListTab;
        $(this).toggleClass('active', selected)
            .attr('aria-selected', selected ? 'true' : 'false')
            .attr('tabindex', selected ? '0' : '-1');
    });
    $('#tabShopping .item-list-tab-title').text(uiText('message167'));
    $('#tabNotNeeded .item-list-tab-title').text(uiText('message168'));
    $('#itemList').attr('aria-label', isNotNeeded ? uiText('message169') : uiText('message170'));
    const addLabel = isNotNeeded ? uiText('message171') : uiText('message172');
    $('#addItemForm').attr('aria-label', addLabel);
    $('#addItemForm .add-btn').attr({'aria-label': addLabel, title: addLabel});
    const addPlaceholder = isNotNeeded
        ? uiText('message173')
        : (normalizeLanguage(currentLanguage) === 'he' ? 'הוספת פריט חדש...' : mainText('itemPlaceholder'));
    $('#newItemName').attr('placeholder', addPlaceholder);
}

function selectItemListTab(tab, focusTab = false) {
    if (tab !== 'shopping' && tab !== 'not_needed') return;
    currentItemListTab = tab;
    updateItemListTabs();
    renderVisibleItems();
    if (focusTab) $('#itemListTabs [data-item-list="' + tab + '"]').trigger('focus');
}

$('#itemListTabs .item-list-tab').on('click', function () {
    selectItemListTab($(this).data('item-list'));
}).on('keydown', function (event) {
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.preventDefault();
        selectItemListTab(currentItemListTab === 'shopping' ? 'not_needed' : 'shopping', true);
    }
});

function renderVisibleItems() {
    updateItemListTabs();
    const isNotNeeded = currentItemListTab === 'not_needed';
    const visibleItems = visibleItemsWithPending().filter(item => !!Number(item.is_not_needed) === isNotNeeded);
    const $list = $('#itemList').empty();
    $('#emptyState').toggleClass('hidden', !!visibleItems.length);
    $('#emptyState span').text(mainText('emptyList'));
    $('#emptyState use').attr('href', isNotNeeded ? '/img/tabler-icons.svg#tabler-package' : '/img/tabler-icons.svg#tabler-shopping-cart');
    visibleItems.forEach(item => $list.append(buildRow(item)));
    refreshRelativeTimes();
}

function renderItems(items) {
    const nextItems = Array.isArray(items) ? items : [];
    // Polling runs every few seconds. The API may update non-visible metadata
    // between polls, so compare only what a row actually renders. This keeps
    // the existing DOM (and the reader's scroll position) stable for long text.
    const rowSignature = source => JSON.stringify((source || []).map(item => [
        item.id, item.name, item.quantity, item.is_completed, item.is_staple,
        item.is_not_needed, item.created_by, item.creator, item.image_path,
        item.created_ts || item.created_at, item.completed_ts || item.completed_at,
        item.my_contribution_qty, item.total_limit, item.total_remaining,
        item.comment_count, item.latest_comment_user, item.latest_comment_body,
        item.latest_comment_ts || item.latest_comment_created_at
    ]));
    const unchanged = rowSignature(cachedGroupItems) === rowSignature(nextItems);
    const hasRenderedList = $('#itemList').children().length > 0 || !$('#emptyState').hasClass('hidden');
    cachedGroupItems = nextItems;
    if (!unchanged || !hasRenderedList) {
        renderVisibleItems();
        return;
    }
    updateItemListTabs();
    refreshRelativeTimes();
}

let undoTransferState = null;
let undoTransferTimer = null;

function showUndoTransferToast(itemId, itemName, toNotNeeded) {
    const $toast = $('#undoToast');
    if (!$toast.length) return;
    undoTransferState = { itemId: Number(itemId), revertToNotNeeded: !toNotNeeded };
    const destLabel = toNotNeeded ? uiText('message168') : uiText('message167');
    const msg = normalizeLanguage(currentLanguage) === 'he'
        ? `"${itemName}" הועבר ל"${destLabel}"`
        : `"${itemName}" moved to ${destLabel}`;
    $('#undoToastText').text(msg);
    $toast.removeClass('hidden');
    clearTimeout(undoTransferTimer);
    undoTransferTimer = setTimeout(() => {
        $toast.addClass('hidden');
        undoTransferState = null;
    }, 4500);
}

$('#btnUndoTransfer').on('click', () => {
    const state = undoTransferState;
    $('#undoToast').addClass('hidden');
    clearTimeout(undoTransferTimer);
    undoTransferState = null;
    if (state && state.itemId > 0) {
        moveItemBetweenLists(state.itemId, state.revertToNotNeeded, { skipConfirm: true, showUndo: false });
    }
});

async function moveItemBetweenLists(itemId, toNotNeeded, { skipConfirm = false, showUndo = false } = {}) {
    if (Number(itemId) < 1) return;
    const item = visibleItemsWithPending().find(candidate => Number(candidate.id) === Number(itemId));
    const itemName = String(item?.name || uiText('message114'));
    if (toNotNeeded && !skipConfirm) {
        if (!(await showStyledConfirm(mainText('moveToNotNeededConfirm', { item: itemName })))) return false;
    }
    queueOfflineAction({ type: 'move', itemId: Number(itemId), payload: { is_not_needed: !!toNotNeeded } });
    if (showUndo) showUndoTransferToast(itemId, itemName, !!toNotNeeded);
    return true;
}

function attachItemSwipe(wrapEl, rowEl, item, isNotNeeded) {
    if (!wrapEl || !rowEl || item._temporary) return;
    let startX = 0, startY = 0, dx = 0, tracking = false, horizontal = null;
    const interactiveSelector = '.item-check, .qty-control, .item-actions-trigger, .item-thumb-button, .item-note-chip';

    rowEl.addEventListener('pointerdown', e => {
        if (e.button && e.button !== 0) return;
        if (e.target && e.target.closest(interactiveSelector)) return;
        startX = e.clientX;
        startY = e.clientY;
        dx = 0;
        tracking = true;
        horizontal = null;
    });

    rowEl.addEventListener('pointermove', e => {
        if (!tracking) return;
        const diffX = e.clientX - startX;
        const diffY = e.clientY - startY;
        if (horizontal === null) {
            if (Math.abs(diffX) < 10 && Math.abs(diffY) < 10) return;
            if (Math.abs(diffX) <= Math.abs(diffY) * 1.15) {
                tracking = false;
                return;
            }
            horizontal = true;
            wrapEl.classList.add('dragging', 'swiping');
            try { rowEl.setPointerCapture(e.pointerId); } catch (_) {}
        }
        const maxDrag = Math.max(160, rowEl.offsetWidth * 0.55);
        if (!isNotNeeded && diffX < 0) dx = Math.max(diffX, -maxDrag);
        else if (isNotNeeded && diffX > 0) dx = Math.min(diffX, maxDrag);
        else dx = 0;
        rowEl.style.transform = `translateX(${dx}px)`;
    });

    const finishSwipe = () => {
        if (!tracking) return;
        tracking = false;
        wrapEl.classList.remove('dragging');
        if (!horizontal) return;
        const threshold = Math.max(72, rowEl.offsetWidth * 0.35);
        if (Math.abs(dx) >= threshold) {
            rowEl.style.transform = `translateX(${dx < 0 ? '-100%' : '100%'})`;
            setTimeout(() => {
                moveItemBetweenLists(item.id, !isNotNeeded, { skipConfirm: true, showUndo: true });
            }, 210);
        } else {
            rowEl.style.transform = 'translateX(0)';
            setTimeout(() => wrapEl.classList.remove('swiping'), 220);
        }
    };

    rowEl.addEventListener('pointerup', finishSwipe);
    rowEl.addEventListener('pointercancel', finishSwipe);
}

function normalizeItemImagePath(imagePath) {
    const raw = String(imagePath || '').trim();
    if (!raw) return '';
    if (/^(?:data:|blob:|https?:\/\/|\/)/i.test(raw)) return raw;
    return '/' + raw.replace(/^\.\//, '');
}

function resolveItemImageUrl(item) {
    const raw = String(item?.image_path || '').trim();
    if (!raw) return '';
    if (/^(?:data:|blob:|https?:\/\/|\/api\/)/i.test(raw)) return raw;
    const itemId = Number(item?.id || 0);
    if (itemId > 0) {
        return `/api/items/${itemId}/image?v=${encodeURIComponent(raw)}`;
    }
    return normalizeItemImagePath(raw);
}

function buildRow(item) {
    const isDone = !!Number(item.is_completed);
    const isCreator = Number(currentUserId) === Number(item.created_by);
    const isStaple = !!Number(item.is_staple);
    const isNotNeeded = !!Number(item.is_not_needed);
    const canDelete = isStaple ? currentGroupCanRename : (isCreator || currentGroupCanRename);
    const myContributionQty = Math.max(0, Number(item.my_contribution_qty) || 0);
    const totalLimit = Math.max(0, Number(item.total_limit) || 10);
    const totalRemaining = Math.max(0, Number(item.total_remaining) || Math.max(0, totalLimit - Number(item.quantity || 0)));
    const timeValue = isDone ? (item.completed_ts || item.completed_at) : (item.created_ts || item.created_at);
    const person = item.creator;
    const latestComment = item.latest_comment_body ? {
        user: item.latest_comment_user || '',
        body: item.latest_comment_body || '',
        createdAt: item.latest_comment_ts || item.latest_comment_created_at || ''
    } : null;
    const commentCount = Math.max(0, Number(item.comment_count) || (latestComment ? 1 : 0));
    // The latest note is visible in the row. Show a numeric badge only when
    // there are multiple comments that haven't been acknowledged yet.
    const showCommentCount = commentCount > 1 && !hasSeenItemComments(item);
    const imagePath = String(item.image_path || '').trim();
    const rawItemName = String(item.name || '').trim();
    const actionName = rawItemName || uiText('message174');
    const isImageOnly = !rawItemName && !!imagePath;

    const $check = $('<button type="button" class="item-check">')
        .attr('role', isNotNeeded ? 'button' : 'checkbox')
        .attr('aria-label', isNotNeeded ? uiText('message120') : (isDone ? uiText('message175') : uiText('message176')));
    if (!isNotNeeded) $check.attr('aria-pressed', isDone);
    if (isNotNeeded) {
        $check.addClass('item-return-check').append(tablerIcon('plus'))
            .on('click', () => moveItemBetweenLists(item.id, false));
    } else {
        if (isDone) $check.append(tablerIcon('check'));
        if (isDone) $check.on('click', () => uncompleteItem(item.id));
        else $check.on('click', function () { requestCompleteItem(item, this); });
    }

    const metaRel = relTime(timeValue);
    const metaText = isDone
        ? `${uiText('message177')} ${metaRel}`.trim()
        : (person ? `${person} · ${metaRel}` : metaRel);

    const $actionsButton = $('<button type="button" class="item-actions-trigger">')
        .attr('aria-label', showCommentCount
            ? uiText('message178', [commentCount], [commentCount])
            : commentCount > 0 ? uiText('message179') : uiText('message116'))
        .append(tablerIcon('dots'))
        .on('click', function () {
            openItemActionsModal({
                id: Number(item.id),
                name: rawItemName,
                actionName,
                metaText,
                commentCount,
                showCommentCount,
                hasImage: !!imagePath,
                isCreator,
                isStaple,
                stapleRepeatEvery: item.staple_repeat_every,
                stapleRepeatUnit: item.staple_repeat_unit,
                isNotNeeded,
                canDelete
            }, this);
        });
    if (showCommentCount) {
        $actionsButton.append($('<span class="item-comment-badge" aria-hidden="true">').text(commentCount));
    }

    const $titleWrap = $('<div class="item-title-wrap">');
    let $thumbButton = null;
    if (imagePath) {
        const primarySrc = resolveItemImageUrl(item);
        const fallbackSrc = normalizeItemImagePath(imagePath);
        const imageAlt = rawItemName ? uiText('message180', [rawItemName], [rawItemName]) : uiText('message181');
        const imageAria = rawItemName ? uiText('message182', [rawItemName], [rawItemName]) : uiText('message183');
        const $thumbImage = $('<img class="item-thumb">')
            .attr({
                src: primarySrc,
                alt: imageAlt
            })
            .on('error', function () {
                const $img = $(this);
                if (fallbackSrc && fallbackSrc !== $img.attr('src') && !$img.data('fallbackTried')) {
                    $img.data('fallbackTried', true).attr('src', fallbackSrc);
                    return;
                }
                $img.closest('.item-thumb-button').remove();
            });

        $thumbButton = $('<button type="button" class="item-thumb-button">')
            .attr('aria-label', imageAria)
            .append($thumbImage)
            .on('click', function () {
                showImagePreview($thumbImage.attr('src') || primarySrc, rawItemName, this);
            });
    }

    const itemQuantity = Math.max(0, Number(item.quantity) || 0);
    const hideQtyAdjust = isDone || isNotNeeded;
    const canDecreaseQuantity = isCreator ? itemQuantity > 1 : myContributionQty > 0;
    const $minus = $('<button type="button" class="qty-btn minus">')
        .attr('aria-label', uiText('message184'))
        .append(tablerIcon('minus'))
        .toggleClass('hidden', hideQtyAdjust)
        .prop('disabled', hideQtyAdjust || !canDecreaseQuantity)
        .on('click', () => adjustContribution(item.id, -1));

    const $plus = $('<button type="button" class="qty-btn plus">')
        .attr('aria-label', uiText('message185'))
        .append(tablerIcon('plus'))
        .prop('disabled', hideQtyAdjust || totalRemaining <= 0)
        .toggleClass('hidden', hideQtyAdjust)
        .on('click', () => adjustContribution(item.id, 1));

    const $qtyControl = $('<div class="qty-control">')
        .toggleClass('hidden', hideQtyAdjust && itemQuantity <= 1)
        .append(
            $plus,
            $('<span class="item-qty" aria-live="polite">').text(String(item.quantity)),
            $minus
        );

    const $nameAndActions = $('<div class="item-name-and-actions">')
        .toggleClass('image-only', isImageOnly);
    if (rawItemName) {
        $nameAndActions.append(
            $('<div class="item-name">').text(rawItemName).toggleClass('done', isDone)
        );
    }
    if (isStaple) {
        $nameAndActions.append(
            $('<div class="item-badges">').append($('<span class="staple-badge">').text(uiText('message186')))
        );
    }
    if (rawItemName || isStaple) $titleWrap.append($nameAndActions);

    const $head = $('<div class="item-head">').append($titleWrap);
    const $body = $('<div class="item-body">').append($head);
    if (commentCount > 0 && latestComment) {
        const $chip = $('<button type="button" class="item-note-chip">')
            .attr('aria-label', uiText('message187', [actionName], [actionName]))
            .append(tablerIcon('message-circle'),
                $('<span>').text(uiText('message188', [latestComment.body], [latestComment.body])));
        $chip.on('click', function () { openCommentsModal(item.id, actionName, this); });
        $body.append($chip);
    }
    if (item._pending) $body.append($('<span class="item-pending-label">').text(item._pending));

    const $row = $('<div class="item-row">')
        .attr('data-item-id', item.id)
        .toggleClass('image-only', isImageOnly)
        .toggleClass('staple-item', isStaple)
        .toggleClass('not-needed-item', isNotNeeded)
        .toggleClass('pending-sync', !!item._pending)
        .append($check, $thumbButton, $body, $qtyControl, $actionsButton);

    const $swipeBg = $('<div class="item-swipe-bg" aria-hidden="true">')
        .addClass(isNotNeeded ? 'to-buy' : 'to-not-needed')
        .append(
            tablerIcon('refresh'),
            $('<span>').text(isNotNeeded ? uiText('message167') : uiText('message168'))
        );

    const $swipeWrap = $('<li class="item-swipe-wrap">')
        .attr('data-item-id', item.id)
        .append($swipeBg, $row);

    attachItemSwipe($swipeWrap[0], $row[0], item, isNotNeeded);

    if (item._temporary || !navigator.onLine) {
        // Quantity, comment editing and image upload are online-only.
        $qtyControl.find('button').prop('disabled', true);
        $actionsButton.prop('disabled', true);
        if (item._temporary) {
            $check.prop('disabled', true);
        }
    }
    return $swipeWrap;
}

function handleExistingItemConflict(xhr, name, quantity, isNotNeeded) {
    if (xhr.status !== 409) return false;
    const response = xhr.responseJSON || {};
    const existingItem = response.existing_item;
    if (!existingItem) return false;

    if (!!Number(existingItem.is_not_needed) !== isNotNeeded) {
        const destination = isNotNeeded ? uiText('message168') : uiText('message167');
        const question = uiText('message191', [name, destination], [name, destination]);
        showStyledConfirm(question).then(confirmed => {
            if (!confirmed) return;
            moveItemBetweenLists(existingItem.id, isNotNeeded, { skipConfirm: true });
            resetNewItemComposer();
        });
        return true;
    }

    if (response.can_add_to_existing) {
        showExistingItemSheet(existingItem, quantity);
    } else if (Number(existingItem.total_remaining) <= 0) {
        alert(uiText('message192', [name], [name]));
    } else {
        alert(uiText('message193', [name], [name]));
    }
    return true;
}

$('#btnQtyDown').on('click', () => setNewItemQty((parseInt($('#newItemQty').val(), 10) || 1) - 1));
$('#btnQtyUp').on('click', () => setNewItemQty((parseInt($('#newItemQty').val(), 10) || 1) + 1));
setNewItemQty(1);

$('#addItemForm').on('submit', event => {
    event.preventDefault();
    const name = $('#newItemName').val().trim();
    const quantity = parseInt($('#newItemQty').val(), 10) || 1;
    const isStaple = $('#newItemStaple').is(':checked');
    const isNotNeeded = currentItemListTab === 'not_needed';
    const imageFile = pendingNewItemImage || ($('#newItemImage')[0] && $('#newItemImage')[0].files ? $('#newItemImage')[0].files[0] : null);

    if (!name && !imageFile) {
        alert(uiText('message194'));
        return;
    }

    if (imageFile) {
        if (isOversizedImageFile(imageFile)) {
            alert(imageTooLargeMessage());
            return;
        }
        if (!navigator.onLine) {
            alert(uiText('message195'));
            return;
        }
        const formData = new FormData();
        formData.append('group_id', String(currentGroupId));
        formData.append('name', name);
        formData.append('quantity', String(quantity));
        formData.append('is_staple', isStaple ? '1' : '0');
        formData.append('is_not_needed', isNotNeeded ? '1' : '0');
        formData.append('image', imageFile);

        apiUpload('POST', '/items', formData)
            .done(() => {
                resetNewItemComposer();
                loadItems();
            })
            .fail(xhr => {
                if (!handleExistingItemConflict(xhr, name, quantity, isNotNeeded)) alert(apiErr(xhr));
            });
        return;
    }

    if (!currentUserId) {
        alert(uiText('message196'));
        return;
    }
    const duplicate = visibleItemsWithPending().find(item => String(item.name || '').trim() === name);
    if (duplicate) {
        if (navigator.onLine && !duplicate._temporary && !duplicate._pending) {
            handleExistingItemConflict({
                status: 409,
                responseJSON: {
                    existing_item: duplicate,
                    can_add_to_existing: !Number(duplicate.is_completed) && Number(duplicate.total_remaining) > 0
                }
            }, name, quantity, isNotNeeded);
        } else {
            alert(uiText('message197', [name], [name]));
        }
        return;
    }
    if (queueOfflineAction({
        type: 'add', localId: -(Date.now() * 1000 + Math.floor(Math.random() * 1000)),
        payload: { name, quantity, is_staple: isStaple, is_not_needed: isNotNeeded }
    })) resetNewItemComposer();
});

function requestCompleteItem(item, trigger) {
    if (Number(item.id) < 1) return;
    if (Number(item.comment_count) > 0 && item.latest_comment_body && !hasSeenItemComments(item)) {
        noteReminderContext = { itemId: Number(item.id), itemName: item.name || '', trigger, item };
        $('#itemNoteReminderTitle').text(uiText('message198'));
        $('#itemNoteReminderItem').text(item.name || uiText('message174'));
        const author = item.latest_comment_user ? `${item.latest_comment_user}: ` : '';
        $('#itemNoteReminderText').text(`${author}${item.latest_comment_body}`);
        const more = Math.max(0, Number(item.comment_count) - 1);
        $('#itemNoteReminderMore').text(uiText('message199', [more], [more]))
            .toggleClass('hidden', more < 1);
        $('#btnItemNoteConfirm').text(uiText('message200'));
        $('#btnItemNoteCancel').text(uiText('message201'));
        $('#itemNoteReminderModal').removeClass('hidden');
        $('#btnItemNoteCancel').trigger('focus');
    } else {
        completeItem(item.id);
    }
}
function closeNoteReminder() {
    $('#itemNoteReminderModal').addClass('hidden');
    const previous = noteReminderContext;
    noteReminderContext = null;
    if (previous?.trigger && document.contains(previous.trigger)) previous.trigger.focus();
    return previous;
}
$('#btnItemNoteConfirm').on('click', () => {
    const context = closeNoteReminder();
    if (context) {
        acknowledgeItemComments(context.item);
        completeItem(context.itemId);
    }
});
$('#btnItemNoteCancel').on('click', () => {
    const context = closeNoteReminder();
    if (!context) return;
    if (navigator.onLine) openCommentsModal(context.itemId, context.itemName, context.trigger);
    else alert(uiText('message202'));
});
$('#itemNoteReminderModal').on('click', event => {
    if (event.target && event.target.id === 'itemNoteReminderModal') closeNoteReminder();
});
function completeItem(id) {
    queueOfflineAction({ type: 'complete', itemId: Number(id) });
}
function uncompleteItem(id) {
    queueOfflineAction({ type: 'uncomplete', itemId: Number(id) });
}
async function deleteItem(id, name) {
    if (!(await showStyledConfirm(uiText('message203', [name], [name])))) return;
    apiCall('DELETE', `/items/${id}`).done(loadItems).fail(xhr => alert(apiErr(xhr)));
}

function addComment(itemId, itemName, onAdded, trigger) {
    const id = Number(itemId) || null;
    if (!id) return;

    commentComposerReturnFocus = trigger || document.activeElement;
    commentComposerContext = {
        itemId: id,
        itemName: String(itemName || '').trim()
    };
    commentComposerOnAdded = typeof onAdded === 'function' ? onAdded : null;

    const target = commentComposerContext.itemName
        ? uiText('message204', [commentComposerContext.itemName], [commentComposerContext.itemName])
        : '';
    $('#commentComposerTarget').text(target).toggleClass('hidden', !target);
    $('#commentComposerBody').val('').removeAttr('aria-invalid');
    $('#commentComposerError').text('').addClass('hidden');
    $('#commentComposerModal').removeClass('hidden');
    $('body').addClass('comment-composer-open');
    $('#commentComposerBody').trigger('focus');
}

function hideCommentComposer(restoreFocus = true) {
    const $modal = $('#commentComposerModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;

    $modal.addClass('hidden');
    $('body').removeClass('comment-composer-open');
    $('#commentComposerBody').val('').removeAttr('aria-invalid');
    $('#commentComposerError').text('').addClass('hidden');
    $('#commentComposerTarget').text('').addClass('hidden');
    commentComposerContext = null;
    commentComposerOnAdded = null;

    if (restoreFocus && commentComposerReturnFocus && document.contains(commentComposerReturnFocus)) {
        commentComposerReturnFocus.focus();
    }
    commentComposerReturnFocus = null;
}

function submitComment() {
    if (!commentComposerContext) return;
    const body = String($('#commentComposerBody').val() || '').trim();
    if (!body) {
        $('#commentComposerBody').attr('aria-invalid', 'true').trigger('focus');
        $('#commentComposerError').text(uiText('message205')).removeClass('hidden');
        return;
    }
    if (Array.from(body).length > 500) {
        $('#commentComposerBody').attr('aria-invalid', 'true').trigger('focus');
        $('#commentComposerError').text(uiText('message206')).removeClass('hidden');
        return;
    }

    const context = {...commentComposerContext};
    const onAdded = commentComposerOnAdded;
    const $button = $('#btnSubmitComment').prop('disabled', true).text(uiText('message207'));
    apiCall('POST', `/items/${context.itemId}/comments`, { body })
        .done(() => {
            hideCommentComposer(false);
            loadItems();
            if (typeof onAdded === 'function') onAdded();
        })
        .fail(xhr => {
            $('#commentComposerBody').attr('aria-invalid', 'true');
            $('#commentComposerError').text(apiErr(xhr)).removeClass('hidden');
        })
        .always(() => $button.prop('disabled', false).text(mainText('saveComment')));
}

$('#commentComposerClose, #btnCancelComment').on('click', () => hideCommentComposer());
$('#commentComposerModal').on('click', event => {
    if (event.target && event.target.id === 'commentComposerModal') hideCommentComposer();
});
$('#commentComposerBody').on('input', function () {
    $(this).removeAttr('aria-invalid');
    $('#commentComposerError').text('').addClass('hidden');
}).on('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') submitComment();
});
$('#btnSubmitComment').on('click', submitComment);

function pickItemImage(itemId, itemName) {
    const $input = $('<input type="file" accept="image/*" class="hidden">').appendTo('body');
    $input.on('change', function () {
        const file = this.files && this.files[0] ? this.files[0] : null;
        if (!file) {
            $input.remove();
            return;
        }
        if (isOversizedImageFile(file)) {
            alert(imageTooLargeMessage());
            $input.remove();
            return;
        }

        const formData = new FormData();
        formData.append('image', file);

        apiUpload('POST', `/items/${itemId}/image`, formData)
            .done(() => {
                loadItems();
            })
            .fail(xhr => alert(apiErr(xhr)))
            .always(() => $input.remove());
    });
    $input.trigger('click');
}

function adjustContribution(itemId, delta) {
    const method = delta > 0 ? 'POST' : 'DELETE';
    const $row = $(`.item-row[data-item-id="${itemId}"]`);
    const $buttons = $row.find('.qty-btn').prop('disabled', true);

    apiCall(method, `/items/${itemId}/contribution`, { quantity: Math.abs(delta) })
        .done(response => {
            const updated = response && response.item ? response.item : null;
            if (updated) {
                const quantity = Math.max(0, Number(updated.quantity) || 0);
                const myQuantity = Math.max(0, Number(updated.my_contribution_qty) || 0);
                const remaining = Math.max(0, Number(updated.total_remaining) || 0);
                const isCreator = Number(currentUserId) === Number(updated.created_by);
                const canDecrease = isCreator ? quantity > 1 : myQuantity > 0;

                $row.find('.item-qty').text('×' + quantity);
                $row.find('.qty-btn.minus')
                    .toggleClass('hidden', !canDecrease)
                    .prop('disabled', !canDecrease);
                $row.find('.qty-btn.plus').prop('disabled', remaining <= 0);
            } else {
                $buttons.prop('disabled', false);
            }

            loadItems();
            loadActivity();
            loadNotifications();
        })
        .fail(xhr => {
            $buttons.prop('disabled', false);
            alert(apiErr(xhr));
        });
}

function showExistingItemSheet(item, requestedQty) {
    const remaining = Math.max(0, Number(item.total_remaining) || 0);
    const allowedQty = remaining > 0 ? Math.min(Math.max(1, Number(requestedQty) || 1), remaining) : 0;
    pendingExistingItem = {
        id: Number(item.id),
        name: item.name,
        quantity: allowedQty || Math.max(1, Number(requestedQty) || 1),
        remaining
    };

    $('#existingItemTitle').text(uiText('message208'));
    const $text = $('#existingItemText').empty();
    $text.append(
        $('<span>').text(uiText('message209', [item.name], [item.name])),
        $('<br>'),
        $('<span>').html(
            remaining > 0
                ? uiText('message210', [remaining], [remaining])
                : uiText('message211')
        )
    );
    $('#btnExistingItemAdd')
        .toggleClass('hidden', remaining <= 0)
        .prop('disabled', remaining <= 0)
        .text(remaining > 0 ? uiText('message212', [pendingExistingItem.quantity], [pendingExistingItem.quantity]) : uiText('message213'));
    $('#existingItemSheet').removeClass('hidden');
    $('#btnExistingItemAdd').trigger('focus');
}

function hideExistingItemSheet() {
    pendingExistingItem = null;
    $('#existingItemSheet').addClass('hidden');
}

$('#btnExistingItemCancel').on('click', hideExistingItemSheet);
$('#existingItemSheet').on('click', event => {
    if (event.target && event.target.id === 'existingItemSheet') hideExistingItemSheet();
});

$('#btnExistingItemAdd').on('click', () => {
    if (!pendingExistingItem) return;

    const { id, quantity } = pendingExistingItem;
    apiCall('POST', `/items/${id}/contribution`, { quantity })
        .done(() => {
            hideExistingItemSheet();
            resetNewItemComposer();
            loadItems();
            loadNotifications();
        })
        .fail(xhr => {
            hideExistingItemSheet();
            alert(apiErr(xhr));
        });
});

$(document).on('keydown', event => {
    if (event.key === 'Escape' && !$('#existingItemSheet').hasClass('hidden')) {
        hideExistingItemSheet();
    }
});

// Notifications
function loadNotifications() {
    subscribeBrowserPush();
    if (!currentGroupId) {
        notificationsPanelOpen = false;
        $('#btnNotifications, #notifBadge, #notifPanel').addClass('hidden');
        $('#notifBadge').text('');
        return;
    }
    $('#btnNotifications').removeClass('hidden');
    apiCall('GET', `/notifications?group_id=${encodeURIComponent(currentGroupId)}`).done(renderNotifs).fail(() => {});
}

function renderNotifs(notifications) {
    notifications = Array.isArray(notifications) ? notifications : [];
    const unread = notifications.filter(notification => !Number(notification.is_read));
    $('#notifBadge').text(unread.length).toggleClass('hidden', !unread.length);

    const $panel = $('#notifPanel').empty();
    if (!unread.length) {
        notificationsPanelOpen = false;
        $panel.addClass('hidden');
        return;
    }

    const visible = unread.slice(0, 3);
    $panel.append(
        $('<div class="notif-panel-head">').append(
            $('<span class="notif-panel-title">').text(uiText('message214')),
            $('<button type="button" class="btn-clear-notifications" id="btnClearNotifications">').text(uiText('message215'))
        )
    );

    visible.forEach(notification => {
        const $close = $('<button class="notif-x">')
            .attr('aria-label', uiText('message216'))
            .append(tablerIcon('x'))
            .on('click', () => apiCall('PATCH', `/notifications/${notification.id}/read?group_id=${encodeURIComponent(currentGroupId)}`).done(loadNotifications));

        const text = notificationText(notification);
        $panel.append(
            $('<div class="notif-item">').append(
                $('<span>').append(
                    $('<span class="notif-actor">').text(notification.actor),
                    document.createTextNode(' ' + text)
                ),
                $close
            )
        );
    });

    $panel.toggleClass('hidden', !notificationsPanelOpen);
}

function notificationText(notification) {
    const amount = Math.max(1, Number(notification.amount) || 1);
    const itemName = String(notification.item_name || '').trim() || uiText('message217');
    const action = notification.event_type || 'completed';

    switch (action) {
        case 'contribution_added':
            return amount === 1
                ? uiText('message218', [itemName], [itemName])
                : uiText('message219', [amount, itemName], [amount, itemName]);
        case 'contribution_removed':
            return amount === 1
                ? uiText('message220', [itemName], [itemName])
                : uiText('message221', [amount, itemName], [amount, itemName]);
        case 'completed':
        default:
            return uiText('message222', [itemName], [itemName]);
    }
}

$(document).on('click', '#btnClearNotifications', () => {
    apiCall('DELETE', `/notifications?group_id=${encodeURIComponent(currentGroupId)}`)
        .done(() => {
            notificationsPanelOpen = false;
            $('#notifPanel').addClass('hidden').empty();
            loadNotifications();
        })
        .fail(xhr => alert(apiErr(xhr)));
});

$('#btnNotifications').on('click', () => {
    if (!currentGroupId) return;
    subscribeBrowserPush({ requestPermission: true });
    notificationsPanelOpen = !notificationsPanelOpen;
    if (!notificationsPanelOpen) {
        $('#notifPanel').addClass('hidden');
        return;
    }

    $('#notifPanel').removeClass('hidden');
    loadNotifications();
});

// Members
function updateMemberCount(count) {
    const safeCount = Number.isFinite(Number(count)) ? Math.max(0, Number(count)) : 0;
    $('#memberCount').text(safeCount);
    $('.nav-btn[data-tab="members"]').attr('aria-label', uiText('message223', [safeCount], [safeCount]));
}

function loadMembers() {
    if (!currentGroupId) {
        updateMemberCount(0);
        return;
    }

    apiCall('GET', `/groups/${currentGroupId}/members`)
        .done(response => {
            const members = Array.isArray(response.members) ? response.members : [];
            const currentMember = members.find(member => Number(member.id) === Number(currentUserId));
            if (currentMember && currentMember.username) {
                currentUsername = String(currentMember.username);
            }
            updateMemberCount(members.length);
            currentGroupCanRename = !!response.can_manage;
            currentGroupCanDelete = !!response.can_delete;
            $('#btnRenameGroup').toggleClass('hidden', !currentGroupCanRename);
            updateGroupActions();

            const saved = sessionStorage.getItem('last_group');
            if (saved) {
                try {
                    const group = JSON.parse(saved);
                    group.can_rename = currentGroupCanRename;
                    group.can_delete = currentGroupCanDelete;
                    sessionStorage.setItem('last_group', JSON.stringify(group));
                } catch (e) {
                    // Ignore invalid session data.
                }
            }

            renderMemberJoinRequests(Array.isArray(response.join_requests) ? response.join_requests : []);
            renderMembers(members);
        })
        .fail(xhr => alert(apiErr(xhr)));
}

function renderMembers(members) {
    const $list = $('#memberList').empty();
    $('#membersEmpty').toggleClass('hidden', !!members.length);

    members.forEach(member => {
        const labels = [];
        if (member.is_creator) labels.push(uiText('message224'));
        if (Number(member.id) === Number(currentUserId)) labels.push(uiText('message225'));

        const $details = $('<div class="member-details">').append(
            $('<div class="member-name">').text(member.username),
            $('<div class="member-role">').text(labels.join(' - ') || uiText('message226'))
        );

        const photo = safeProfilePhoto(member.profile_image_path);
        const $avatar = $('<button type="button" class="profile-avatar member-avatar">').attr('aria-label', mainText('profilePhotoView') + ' · ' + member.username).prop('disabled', !photo);
        fillProfileAvatar($avatar, photo);
        $avatar.on('click', function () { showImagePreview(photo, member.username, this); $('#imagePreviewImage').attr('alt', mainText('profilePhoto')); });
        const $row = $('<li class="member-row">').append($avatar, $details);
        const $actions = $('<div class="member-actions">');

        if (Number(member.id) !== Number(currentUserId)) {
            $actions.append(
                $('<button type="button" class="btn-report-member">')
                    .attr('aria-label', uiText('message227', [member.username], [member.username]))
                    .append(tablerIcon('flag'))
                    .on('click', function () {
                        openReportModal('user', member.id, member.username, this);
                    })
            );
        }

        if (currentGroupCanRename && !member.is_creator) {
            $actions.append(
                $('<button class="btn-remove-member">')
                    .attr('aria-label', uiText('message228', [member.username], [member.username]))
                    .text(uiText('message229'))
                    .on('click', () => removeMember(member.id, member.username))
            );
        }

        if ($actions.children().length) $row.append($actions);
        $list.append($row);
    });
}

function renderMemberJoinRequests(requests) {
    const canManage = currentGroupCanRename;
    const $section = $('#memberJoinRequests').toggleClass('hidden', !canManage || !requests.length);
    if (!canManage || !requests.length) return;
    const $list = $('#memberJoinRequestList').empty();
    $('#memberJoinRequestCount').text(requests.length);
    $('#memberJoinRequestsEmpty').toggleClass('hidden', requests.length > 0);
    requests.forEach(request => {
        $list.append(
            $('<li class="group-admin-row">').append(
                $('<div class="group-admin-row-copy">').append(
                    $('<strong>').text(request.username || uiText('message107')),
                    $('<span>').text(uiText('message230'))
                ),
                $('<div class="group-admin-request-actions">').append(
                    $('<button type="button" class="group-admin-approve">').text(uiText('message231')).on('click', () => resolveJoinRequest(request.id, 'approve')),
                    $('<button type="button" class="group-admin-reject">').text(uiText('message232')).on('click', () => resolveJoinRequest(request.id, 'reject'))
                )
            )
        );
    });
}

async function removeMember(userId, username) {
    if (!currentGroupId || !currentGroupCanRename) return;
    if (!(await showStyledConfirm(uiText('message233', [username], [username])))) return;

    apiCall('DELETE', `/groups/${currentGroupId}/members?user_id=${encodeURIComponent(userId)}`)
        .done(loadMembers)
        .fail(xhr => alert(apiErr(xhr)));
}

// Group management
function openGroupManagement() {
    if (!currentGroupId || !currentGroupCanRename) return;
    closeMobileGroupMenu();
    $('.nav-btn').removeClass('active').removeAttr('aria-current');
    showScreen('screenGroupAdmin');
    $('#btnNotifications, #notifPanel').addClass('hidden');
    notificationsPanelOpen = false;
    loadGroupManagement();
    requestAnimationFrame(syncFixedUiOffsets);
}

function closeGroupManagement() {
    if (!currentGroupId) return;
    showScreen('screenItems');
    $('.nav-btn').removeClass('active').removeAttr('aria-current');
    $('.nav-btn[data-tab="items"]').addClass('active').attr('aria-current', 'page');
    $('#btnNotifications').removeClass('hidden');
    loadItems();
    requestAnimationFrame(syncFixedUiOffsets);
}

function setGroupAdminStatus(message, isError = false) {
    $('#groupAdminEmailStatus')
        .text(message || '')
        .toggleClass('hidden', !message)
        .toggleClass('is-error', !!isError);
}

function loadGroupManagement() {
    if (!currentGroupId || !currentGroupCanRename) return;
    $('#groupAdminMemberList, #groupAdminContentList').empty();
    $('#groupAdminMembersEmpty, #groupAdminContentEmpty').addClass('hidden');
    $('#groupEmailNotifications').prop('disabled', true);
    setGroupAdminStatus(uiText('message234'));

    apiCall('GET', `/groups/${currentGroupId}/management`)
        .done(response => {
            const group = response && response.group ? response.group : {};
            const members = response && Array.isArray(response.members) ? response.members : [];
            const items = response && Array.isArray(response.items) ? response.items : [];
            $('#groupEmailNotifications').prop('checked', !!group.notify_creator_on_item_taken).prop('disabled', false);
            $('#groupMemberLimit').val(Math.max(0, Number(group.member_limit) || 0));
            renderGroupAdminMembers(members);
            renderGroupAdminContent(items);
            setGroupAdminStatus('');
        })
        .fail(xhr => {
            setGroupAdminStatus(apiErr(xhr), true);
            if (xhr.status === 403) {
                currentGroupCanRename = false;
                updateGroupActions();
                closeGroupManagement();
            }
        });
}

function resolveJoinRequest(requestId, action) {
    if (!currentGroupId || !currentGroupCanRename) return;
    apiCall('POST', `/groups/${currentGroupId}/join-requests`, { request_id: requestId, action })
        .done(loadMembers)
        .fail(xhr => {
            if (xhr.status === 404 && xhr.responseJSON?.error === 'Join request not found or expired') {
                loadMembers();
                alert(joinExpiryCopy().stale);
            } else alert(apiErr(xhr));
        });
}

function renderGroupAdminMembers(members) {
    const $list = $('#groupAdminMemberList').empty();
    $('#groupAdminMemberCount').text(members.length);
    $('#groupAdminMembersEmpty').toggleClass('hidden', members.length > 1);

    members.forEach(member => {
        const isCreator = !!member.is_creator;
        const isManager = !!member.is_manager;
        const role = isCreator ? uiText('message224') : (isManager ? uiText('message235') : uiText('message236'));
        const $row = $('<li class="group-admin-row">').append(
            $('<div class="group-admin-row-copy">').append(
                $('<strong>').text(member.username || uiText('message107')),
                $('<span>').text(role)
            )
        );
        if (!isCreator) {
            $row.append(
                $('<div class="group-admin-request-actions">').append(
                    $('<button type="button" class="group-admin-approve">')
                        .text(isManager ? uiText('message237') : uiText('message238'))
                        .on('click', () => setGroupManager(member.id, !isManager)),
                    $('<button type="button" class="group-admin-remove">')
                        .text(uiText('message239'))
                        .on('click', () => removeManagedMember(member.id, member.username))
                )
            );
        }
        $list.append($row);
    });
}

function setGroupManager(userId, isManager) {
    apiCall('POST', `/groups/${currentGroupId}/managers`, { user_id: userId, is_manager: isManager })
        .done(loadGroupManagement)
        .fail(xhr => setGroupAdminStatus(apiErr(xhr), true));
}

async function removeManagedMember(userId, username) {
    if (!currentGroupId || !currentGroupCanRename) return;
    if (!(await showStyledConfirm(uiText('message233', [username], [username])))) return;
    apiCall('DELETE', `/groups/${currentGroupId}/members?user_id=${encodeURIComponent(userId)}`)
        .done(() => {
            loadGroupManagement();
            loadMembers();
        })
        .fail(xhr => setGroupAdminStatus(apiErr(xhr), true));
}

function renderGroupAdminContent(items) {
    const $list = $('#groupAdminContentList').empty();
    $('#groupAdminContentCount').text(items.length);
    $('#groupAdminContentEmpty').toggleClass('hidden', items.length > 0);

    items.forEach(item => {
        const name = String(item.name || '').trim() || uiText('message174');
        const commentCount = Math.max(0, Number(item.comment_count) || 0);
        const status = Number(item.is_completed) ? uiText('message240') : uiText('message241');
        const commentDetails = commentCount ? ` - ${mainText('commentsCount', { count: commentCount })}` : '';
        const details = uiText('message242', [item.creator || '', status, commentDetails], [item.creator || '', status, commentDetails]);
        $list.append(
            $('<li class="group-admin-row group-admin-content-row">').append(
                $('<div class="group-admin-row-copy">').append(
                    $('<strong>').text(name),
                    $('<span>').text(details)
                ),
                $('<button type="button" class="group-admin-delete">')
                    .text(uiText('message243'))
                    .on('click', () => deleteManagedItem(item.id, name))
            )
        );
    });
}

async function deleteManagedItem(itemId, name) {
    if (!currentGroupId || !currentGroupCanRename) return;
    if (!(await showStyledConfirm(uiText('message244', [name], [name])))) return;
    apiCall('DELETE', `/items/${itemId}`)
        .done(() => {
            loadGroupManagement();
            loadItems();
            loadActivity();
        })
        .fail(xhr => setGroupAdminStatus(apiErr(xhr), true));
}

$('#btnGroupAdminBack').on('click', closeGroupManagement);
$('#groupEmailNotifications').on('change', function () {
    if (!currentGroupId || !currentGroupCanRename) return;
    const enabled = this.checked;
    const $checkbox = $(this).prop('disabled', true);
    setGroupAdminStatus(uiText('message075'));
    apiCall('PATCH', `/groups/${currentGroupId}/management`, { notify_creator_on_item_taken: enabled })
        .done(response => {
            $checkbox.prop('checked', !!response.notify_creator_on_item_taken);
            setGroupAdminStatus(uiText('message245'));
        })
        .fail(xhr => {
            $checkbox.prop('checked', !enabled);
            setGroupAdminStatus(apiErr(xhr), true);
        })
        .always(() => $checkbox.prop('disabled', false));
});

$('#groupMemberLimit').on('change', function () {
    const limit = Math.max(0, Math.min(1000, Number.parseInt($(this).val(), 10) || 0));
    $(this).val(limit).prop('disabled', true);
    apiCall('PATCH', `/groups/${currentGroupId}/management`, { member_limit: limit })
        .done(() => setGroupAdminStatus(uiText('message246')))
        .fail(xhr => setGroupAdminStatus(apiErr(xhr), true))
        .always(() => $(this).prop('disabled', false));
});

// Share
function buildShareUrl(token) {
    const url = new URL(window.location.href);
    url.search = '';
    url.hash = '';
    url.searchParams.set('t', token);
    return url.toString();
}

function requestShareLink(groupId) {
    const key = Number(groupId);
    if (!key) return Promise.reject(new Error('Missing group ID'));
    if (shareLinkCache.has(key)) return Promise.resolve(shareLinkCache.get(key));
    if (shareLinkRequests.has(key)) return shareLinkRequests.get(key);

    const request = new Promise((resolve, reject) => {
        apiCall('POST', '/invite/create', { group_id: key })
            .done(response => {
                const url = buildShareUrl(response.token);
                shareLinkCache.set(key, url);
                resolve(url);
            })
            .fail(reject);
    }).finally(() => shareLinkRequests.delete(key));

    shareLinkRequests.set(key, request);
    return request;
}

function prefetchShareLink(groupId) {
    requestShareLink(groupId).catch(() => {
        // The visible Share action will report the error if the user opens it.
    });
}

function legacyCopyTextToClipboard(text) {
    return new Promise((resolve, reject) => {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.opacity = '0';
        textarea.style.pointerEvents = 'none';
        document.body.appendChild(textarea);
        textarea.focus();
        textarea.select();

        try {
            const copied = document.execCommand('copy');
            textarea.remove();
            copied ? resolve() : reject(new Error('Copy command failed'));
        } catch (error) {
            textarea.remove();
            reject(error);
        }
    });
}

function copyTextToClipboard(text) {
    if (navigator.clipboard && window.isSecureContext) {
        return navigator.clipboard.writeText(text)
            .catch(() => legacyCopyTextToClipboard(text));
    }
    return legacyCopyTextToClipboard(text);
}

function renderShareLink(url) {
    $('#shareText').text(url).data('link', url).removeClass('share-error');
    $('#btnCopyLink').removeClass('hidden').text(uiText('message247'));
    $('#shareBanner').removeClass('hidden');
}

function markShareCopied() {
    $('#btnCopyLink').removeClass('hidden').text(uiText('message248'));
    setTimeout(() => $('#btnCopyLink').text(uiText('message247')), 2000);
}

function copyVisibleShareLink() {
    const link = String($('#shareText').data('link') || '');
    if (!link) return Promise.reject(new Error('Share link is unavailable'));
    return copyTextToClipboard(link).then(markShareCopied);
}

function showShareBanner(groupId, autoCopy = false) {
    const key = Number(groupId);
    const cachedLink = shareLinkCache.get(key);

    $('#shareText').text(cachedLink || uiText('message249')).removeClass('share-error').removeData('link');
    $('#btnCopyLink').toggleClass('hidden', !cachedLink).text(uiText('message247'));
    $('#shareBanner').removeClass('hidden');

    if (cachedLink) {
        renderShareLink(cachedLink);
        if (autoCopy) {
            copyVisibleShareLink().catch(() => {
                alert(uiText('message250'));
            });
        }
        return;
    }

    requestShareLink(key)
        .then(url => {
            renderShareLink(url);
            if (autoCopy) {
                return copyVisibleShareLink().catch(() => {
                    alert(uiText('message251'));
                });
            }
        })
        .catch(xhr => {
            $('#shareText')
                .text(uiText('message252', [apiErr(xhr)], [apiErr(xhr)]))
                .addClass('share-error');
            $('#btnCopyLink').addClass('hidden');
        });
}

$('#btnCopyLink').on('click', () => {
    copyVisibleShareLink().catch(() => {
        alert(uiText('message253'));
    });
});

$('#btnShareClose').on('click', () => $('#shareBanner').addClass('hidden'));

function hideShareChoice() {
    const $modal = $('#shareChoiceModal');
    if (!$modal.length || $modal.hasClass('hidden')) return;
    $modal.addClass('hidden');
    $('#shareChoiceOptions').removeClass('hidden');
    $('#shareLinkPanel, #shareQrPanel, #shareChoiceStatus').addClass('hidden');
    $('#shareQrCode').empty();
    if ($('#kitchenCameraModal').hasClass('hidden')) $('body').removeClass('report-modal-open');
    if (shareChoiceReturnFocus && document.contains(shareChoiceReturnFocus)) shareChoiceReturnFocus.focus();
    shareChoiceReturnFocus = null;
}

function showShareChoicePanel(mode) {
    $('#shareChoiceOptions').addClass('hidden');
    $('#shareLinkPanel, #shareQrPanel, #shareChoiceStatus').addClass('hidden');
    const groupName = currentGroupName || uiText('message254');
    $('#shareChoiceStatus').text('');
    requestShareLink(currentGroupId)
        .then(url => {
            if (mode === 'link') {
                const message = uiText('message255', [groupName, url], [groupName, url]);
                $('#shareInviteMessage').text(message).data('message', message);
                $('#shareLinkPanel').removeClass('hidden');
                $('#btnCopyInviteMessage').trigger('focus');
                return;
            }
            const $qr = $('#shareQrCode').empty();
            if (typeof QRCode !== 'function') throw new Error('QR code generator unavailable');
            new QRCode($qr[0], { text: url, width: 232, height: 232, correctLevel: QRCode.CorrectLevel.M });
            $('#shareQrPanel').removeClass('hidden');
        })
        .catch(xhr => $('#shareChoiceStatus').text(apiErr(xhr)).removeClass('hidden'));
}

function openShareChoice(groupId, trigger) {
    const key = Number(groupId);
    if (!key) {
        showStyledAlert(uiText('message256'), uiText('message257'));
        return;
    }
    shareChoiceReturnFocus = trigger || document.activeElement;
    $('#shareBanner').addClass('hidden');
    $('#shareChoiceModal').removeClass('hidden');
    $('body').addClass('report-modal-open');
    $('#shareChoiceOptions').removeClass('hidden');
    $('#shareLinkPanel, #shareQrPanel, #shareChoiceStatus').addClass('hidden');
    $('#shareQrCode').empty();
    $('#btnShareLinkMode').trigger('focus');
}

$('#shareChoiceClose').on('click', hideShareChoice);
$('#shareChoiceModal').on('click', event => {
    if (event.target && event.target.id === 'shareChoiceModal') hideShareChoice();
});
$('#btnShareLinkMode').on('click', () => showShareChoicePanel('link'));
$('#btnShareQrMode').on('click', () => showShareChoicePanel('qr'));
$('#btnCopyInviteMessage').on('click', () => {
    const message = String($('#shareInviteMessage').data('message') || '');
    if (!message) return;
    copyTextToClipboard(message)
        .then(() => $('#btnCopyInviteMessage').text(uiText('message248')))
        .catch(() => alert(uiText('message258')));
});

const KITCHEN_MULTI_LABELS = {
    he: { addPhoto: 'הוסף תמונה', replacePhoto: 'החלף', deletePhoto: 'מחק', maxReached: 'מקסימום 3 תמונות לאזור' },
    en: { addPhoto: 'Add photo', replacePhoto: 'Replace', deletePhoto: 'Delete', maxReached: 'Maximum 3 photos per area' },
    ar: { addPhoto: 'إضافة صورة', replacePhoto: 'استبدال', deletePhoto: 'حذف', maxReached: 'بحد أقصى 3 صور لكل قسم' },
    bn: { addPhoto: 'ছবি যোগ করুন', replacePhoto: 'বদলান', deletePhoto: 'মুছুন', maxReached: 'প্রতি এলাকায় সর্বোচ্চ ৩টি ছবি' },
    es: { addPhoto: 'Añadir foto', replacePhoto: 'Reemplazar', deletePhoto: 'Eliminar', maxReached: 'Máximo 3 fotos por zona' },
    fr: { addPhoto: 'Ajouter une photo', replacePhoto: 'Remplacer', deletePhoto: 'Supprimer', maxReached: 'Maximum 3 photos par zone' },
    hi: { addPhoto: 'फ़ोटो जोड़ें', replacePhoto: 'बदलें', deletePhoto: 'हटाएं', maxReached: 'प्रति क्षेत्र अधिकतम 3 फ़ोटो' },
    pt: { addPhoto: 'Adicionar foto', replacePhoto: 'Substituir', deletePhoto: 'Excluir', maxReached: 'Máximo de 3 fotos por área' },
    ru: { addPhoto: 'Добавить фото', replacePhoto: 'Заменить', deletePhoto: 'Удалить', maxReached: 'Максимум 3 фото на зону' },
    ur: { addPhoto: 'تصویر شامل کریں', replacePhoto: 'تبدیل کریں', deletePhoto: 'حذف کریں', maxReached: 'فی حصہ زیادہ سے زیادہ 3 تصاویر' },
    zh: { addPhoto: '添加照片', replacePhoto: '替换', deletePhoto: '删除', maxReached: '每个区域最多3张照片' }
};

function kitchenMultiText(key) {
    const lang = (typeof currentLanguage === 'string' && KITCHEN_MULTI_LABELS[currentLanguage]) ? currentLanguage : 'en';
    return (KITCHEN_MULTI_LABELS[lang] && KITCHEN_MULTI_LABELS[lang][key]) || KITCHEN_MULTI_LABELS.en[key] || '';
}

function kitchenAreaName(area) {
    return getLanguagePack().kitchenAreas?.[area?.code] || area?.code || '';
}

function kitchenAreaPhotosList(entry) {
    if (!entry) return [];
    if (Array.isArray(entry.photos) && entry.photos.length) {
        return entry.photos.filter(item => item && item.image_path).slice(0, KITCHEN_MAX_PHOTOS);
    }
    if (entry.image_path) {
        return [{
            slot: 1,
            image_path: entry.image_path,
            previous_image_path: entry.previous_image_path,
            previous_image_expires_at: entry.previous_image_expires_at,
            updated_at: entry.updated_at,
            updated_ts: entry.updated_ts,
            updated_by: entry.updated_by
        }];
    }
    return [];
}

function kitchenPhotoState(entry) {
    const photos = kitchenAreaPhotosList(entry);
    if (!photos.length) {
        return { key: 'missing', text: uiText('message259') };
    }
    const latestTs = photos.reduce((max, item) => Math.max(max, Number(item.updated_ts || 0)), Number(entry && entry.updated_ts || 0));
    const ageSeconds = Math.max(0, Math.floor(Date.now() / 1000) - latestTs);
    if (ageSeconds <= 86400) return { key: 'fresh', text: uiText('message260') };
    if (ageSeconds <= 259200) return { key: 'check', text: uiText('message261') };
    return { key: 'stale', text: uiText('message262') };
}

function showKitchenImageGallery(photos, startIndex, area, trigger) {
    const areaName = kitchenAreaName(area);
    const slides = photos.map(photo => ({ src: photo.image_path, title: areaName }));
    showImagePreviewGallery(slides, startIndex, trigger);
    $('#imagePreviewModal').addClass('kitchen-image-preview');
}

function renderKitchenAreas(rows) {
    const byArea = new Map((Array.isArray(rows) ? rows : []).map(row => [row.area_code, row]));
    const $list = $('#kitchenAreaList').empty();
    let needsUpdate = 0;

    KITCHEN_AREAS.forEach(area => {
        const entry = byArea.get(area.code);
        const photos = kitchenAreaPhotosList(entry);
        const state = kitchenPhotoState(entry);
        if (state.key !== 'fresh') needsUpdate += 1;
        const areaName = kitchenAreaName(area);
        const $card = $('<article class="kitchen-area-card">').addClass(`kitchen-state-${state.key}`);
        const $badges = $('<div class="kitchen-area-badges">').append(
            $('<span class="kitchen-area-count">').text(`${photos.length}/${KITCHEN_MAX_PHOTOS}`),
            $('<span class="kitchen-area-state">').text(state.text)
        );
        const $head = $('<div class="kitchen-area-head">').append(
            $('<h3>').text(areaName),
            $badges
        );
        const $body = $('<div class="kitchen-area-body">');

        if (photos.length) {
            const $grid = $('<div class="kitchen-photo-grid">').toggleClass('has-multiple', photos.length > 1);
            photos.forEach((photo, idx) => {
                const slot = Number(photo.slot || (idx + 1));
                const $tile = $('<div class="kitchen-photo-tile">');
                const $image = $('<img class="kitchen-area-image">').attr({
                    src: photo.image_path,
                    alt: uiText('message263', [areaName], [areaName])
                });
                $('<button type="button" class="kitchen-image-button">')
                    .attr('aria-label', uiText('message264', [areaName], [areaName]))
                    .append($image)
                    .on('click', function () { showKitchenImageGallery(photos, idx, area, this); })
                    .appendTo($tile);
                $tile.append($('<p class="kitchen-area-meta">').text(uiText('message265', [photo.updated_by || mainText('groupMember')], [photo.updated_by || mainText('groupMember')])));

                const $actions = $('<div class="kitchen-photo-tile-actions">');
                $('<button type="button" class="btn-ghost">')
                    .text(kitchenMultiText('replacePhoto'))
                    .on('click', () => chooseKitchenImage(area.code, slot))
                    .appendTo($actions);
                $('<button type="button" class="btn-ghost kitchen-delete-btn">')
                    .text(kitchenMultiText('deletePhoto'))
                    .on('click', () => deleteKitchenImage(area.code, slot))
                    .appendTo($actions);
                $tile.append($actions);

                if (photo.previous_image_path && photo.previous_image_expires_at) {
                    $('<button type="button" class="btn-ghost kitchen-restore-btn">')
                        .text(uiText('message266'))
                        .on('click', () => restoreKitchenImage(area.code, slot))
                        .appendTo($tile);
                    $tile.append($('<p class="kitchen-previous-note">').text(uiText('message267')));
                }
                $grid.append($tile);
            });
            $body.append($grid);
        } else {
            $body.append($('<p class="kitchen-empty-area">').text(uiText('message268')));
        }

        if (photos.length < KITCHEN_MAX_PHOTOS) {
            const addLabel = photos.length === 0
                ? uiText('message269', [areaName], [areaName])
                : `${kitchenMultiText('addPhoto')} (${photos.length}/${KITCHEN_MAX_PHOTOS})`;
            $('<button type="button" class="btn-primary kitchen-update-btn">')
                .text(addLabel)
                .on('click', () => chooseKitchenImage(area.code, null))
                .appendTo($body);
        }
        $card.append($head, $body).appendTo($list);
    });

    $('#kitchenStatus').text(needsUpdate
        ? uiText('message270', [needsUpdate], [needsUpdate])
        : uiText('message271'));
}

function loadKitchen() {
    if (!currentGroupId) return;
    $('#kitchenStatus').text(uiText('message272'));
    apiCall('GET', `/kitchen?group_id=${currentGroupId}`)
        .done(response => {
            if (response && response.server_now) syncServerClock(response.server_now);
            renderKitchenAreas(response && response.areas);
        })
        .fail(xhr => $('#kitchenStatus').text(apiErr(xhr)));
}

function chooseKitchenImage(areaCode, slot = null) {
    pendingKitchenArea = areaCode;
    pendingKitchenSlot = Number.isInteger(slot) && slot >= 1 && slot <= KITCHEN_MAX_PHOTOS ? slot : null;
    const area = KITCHEN_AREAS.find(entry => entry.code === areaCode);
    $('#kitchenCameraTitle').text(uiText('message269', [kitchenAreaName(area)], [kitchenAreaName(area)]));
    $('#kitchenCameraStatus').text(uiText('message273'));
    $('#kitchenCameraModal').removeClass('hidden');
    $('body').addClass('report-modal-open');

    startKitchenCamera().catch(() => {});
}

function startKitchenCamera() {
    if (kitchenCameraStream) return Promise.resolve($('#kitchenCameraVideo').get(0));
    if (!window.isSecureContext) {
        $('#kitchenCameraStatus').text(uiText('message274'));
        return Promise.reject(new Error('HTTPS required'));
    }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        $('#kitchenCameraStatus').text(uiText('message275'));
        return Promise.reject(new Error('Camera unavailable'));
    }

    return navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
        .then(stream => {
            kitchenCameraStream = stream;
            const video = $('#kitchenCameraVideo').get(0);
            video.srcObject = stream;
            return video.play().then(() => video);
        })
        .then(video => {
            $('#kitchenCameraStatus').text(uiText('message276'));
            return video;
        })
        .catch(error => {
            $('#kitchenCameraStatus').text(uiText('message277'));
            throw error;
        });
}

function hideKitchenCamera() {
    if (kitchenCameraStream) {
        kitchenCameraStream.getTracks().forEach(track => track.stop());
        kitchenCameraStream = null;
    }
    const video = $('#kitchenCameraVideo').get(0);
    if (video) video.srcObject = null;
    $('#kitchenCameraModal').addClass('hidden');
    if ($('#shareChoiceModal').hasClass('hidden')) $('body').removeClass('report-modal-open');
}

function uploadKitchenImage(file, areaCode, fallbackName = '', slot = null) {
    if (!file) {
        $('#kitchenStatus').text(uiText('message278'));
        return;
    }
    if (isOversizedImageFile(file)) {
        $('#kitchenStatus').text(imageTooLargeMessage());
        return;
    }
    if (!areaCode || !currentGroupId) {
        $('#kitchenStatus').text(uiText('message279'));
        return;
    }
    const groupId = Number(currentGroupId);
    if (!Number.isInteger(groupId) || groupId < 1) {
        $('#kitchenStatus').text(uiText('message280'));
        return;
    }
    const formData = new FormData();
    formData.append('image', file, fallbackName || file.name || 'kitchen-photo.jpg');
    hideKitchenCamera();
    $('#kitchenStatus').text(uiText('message281'));
    const slotQuery = Number.isInteger(slot) && slot >= 1 && slot <= KITCHEN_MAX_PHOTOS
        ? `&slot=${encodeURIComponent(slot)}`
        : '&mode=add';
    apiUpload('POST', `/kitchen?group_id=${encodeURIComponent(groupId)}&area=${encodeURIComponent(areaCode)}${slotQuery}`, formData)
        .done(() => loadKitchen())
        .fail(xhr => $('#kitchenStatus').text(apiErr(xhr)));
}

$('#kitchenCameraClose').on('click', hideKitchenCamera);
$('#kitchenCameraModal').on('click', event => {
    if (event.target && event.target.id === 'kitchenCameraModal') hideKitchenCamera();
});
$('#btnKitchenChooseImage').on('click', () => $('#kitchenImageInput').val('').trigger('click'));
function captureKitchenPhoto() {
    const video = $('#kitchenCameraVideo').get(0);
    const canvas = $('#kitchenCameraCanvas').get(0);
    if (!video || !canvas || !video.videoWidth || !pendingKitchenArea) {
        $('#kitchenCameraStatus').text(uiText('message282'));
        startKitchenCamera().then(() => setTimeout(captureKitchenPhoto, 150)).catch(() => {});
        return;
    }
    const areaCode = pendingKitchenArea;
    const targetSlot = pendingKitchenSlot;
    const $captureButton = $('#btnKitchenCameraCapture').prop('disabled', true);
    try {
        const scale = Math.min(1, KITCHEN_CAPTURE_MAX_DIMENSION / Math.max(video.videoWidth, video.videoHeight));
        canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
        canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
        const context = canvas.getContext('2d');
        if (!context) throw new Error('Canvas unavailable');
        context.drawImage(video, 0, 0, canvas.width, canvas.height);
        canvas.toBlob(blob => {
            $captureButton.prop('disabled', false);
            if (!blob) {
                pendingKitchenArea = areaCode;
                pendingKitchenSlot = targetSlot;
                $('#kitchenCameraStatus').text(uiText('message283'));
                return;
            }
            pendingKitchenArea = null;
            pendingKitchenSlot = null;
            uploadKitchenImage(blob, areaCode, 'kitchen-photo.jpg', targetSlot);
        }, 'image/jpeg', KITCHEN_CAPTURE_QUALITY);
    } catch (error) {
        $captureButton.prop('disabled', false);
        pendingKitchenArea = areaCode;
        pendingKitchenSlot = targetSlot;
        $('#kitchenCameraStatus').text(uiText('message284'));
    }
}

$('#btnKitchenCameraCapture').on('click', captureKitchenPhoto);

$('#kitchenImageInput').on('change', function () {
    const file = this.files && this.files[0];
    const areaCode = pendingKitchenArea;
    const targetSlot = pendingKitchenSlot;
    pendingKitchenArea = null;
    pendingKitchenSlot = null;
    uploadKitchenImage(file, areaCode, '', targetSlot);
});

function restoreKitchenImage(areaCode, slot = 1) {
    if (!currentGroupId) return;
    apiCall('PATCH', `/kitchen?group_id=${currentGroupId}&area=${encodeURIComponent(areaCode)}&action=restore&slot=${encodeURIComponent(slot)}`)
        .done(() => loadKitchen())
        .fail(xhr => alert(apiErr(xhr)));
}

function deleteKitchenImage(areaCode, slot) {
    if (!currentGroupId) return;
    apiCall('DELETE', `/kitchen?group_id=${currentGroupId}&area=${encodeURIComponent(areaCode)}&slot=${encodeURIComponent(slot)}`)
        .done(() => loadKitchen())
        .fail(xhr => alert(apiErr(xhr)));
}

// Navigation
$('.nav-btn').on('click', function () {
    const tab = $(this).data('tab');
    closeMobileGroupMenu();
    if (tab === 'share') {
        openShareChoice(currentGroupId, this);
        return;
    }

    $('.nav-btn').removeClass('active').removeAttr('aria-current');
    if (tab === 'kitchen' && !window.matchMedia('(max-width: 600px), (max-width: 900px) and (hover: none) and (pointer: coarse)').matches) {
        return;
    }
    $(this).addClass('active').attr('aria-current', 'page');
    $('#screenItems').toggleClass('hidden', tab !== 'items');
    $('#screenKitchen').toggleClass('hidden', tab !== 'kitchen');
    $('#screenActivity').toggleClass('hidden', tab !== 'activity');
    $('#screenMembers').toggleClass('hidden', tab !== 'members');
    $('#screenGroupAdmin').addClass('hidden');
    $('#btnNotifications').removeClass('hidden');
    if (tab === 'activity') loadActivity();
    if (tab === 'kitchen') loadKitchen();
    if (tab === 'members') loadMembers();
    requestAnimationFrame(syncFixedUiOffsets);
});

// Activity
function loadActivity() {
    if (!currentGroupId) return;

    const labels = getLanguagePack().activityLabels;

    apiCall('GET', `/activity?group_id=${currentGroupId}`)
        .done(response => {
            const items = Array.isArray(response) ? response : (response.items || []);
            if (!Array.isArray(response)) {
                if (response.server_now) syncServerClock(response.server_now);
                if (Object.prototype.hasOwnProperty.call(response, 'can_manage')) {
                    currentGroupCanRename = !!response.can_manage;
                    $('#btnRenameGroup').toggleClass('hidden', !currentGroupCanRename);
                    updateGroupActions();
                }
            }

            const $list = $('#activityList').empty();
            $('#activityEmpty').toggleClass('hidden', !!items.length);
            $('#btnClearActivity').toggleClass('hidden', !currentGroupCanRename || !items.length);

            items.forEach(activity => {
                const timeValue = activity.created_ts || activity.created_at;
                const amount = Math.max(1, Number(activity.quantity) || 1);
                let actionText = labels[activity.action] || activity.action;
                if (activity.action === 'contribution_added') actionText = uiText('message285', [amount], [amount]);
                if (activity.action === 'contribution_removed') actionText = uiText('message286', [amount], [amount]);
                $list.append(
                    $('<li>').append(
                        $('<span class="act-who">').text(activity.username),
                        document.createTextNode(` ${actionText}: ${String(activity.item_name || '').trim() || uiText('message217')} `),
                        $('<span class="act-time relative-time">')
                            .attr('data-time', timeValue || '')
                            .text(`- ${relTime(timeValue)}`)
                    )
                );
            });
            refreshRelativeTimes();
        })
        .fail(xhr => alert(apiErr(xhr)));
}

$('#btnClearActivity').on('click', async () => {
    if (!currentGroupId || !currentGroupCanRename) return;
    if (!(await showStyledConfirm(uiText('message287')))) return;

    apiCall('DELETE', `/activity?group_id=${currentGroupId}`)
        .done(() => loadActivity())
        .fail(xhr => alert(apiErr(xhr)));
});

// Polling
function startPoll() {
    stopPoll();
    pollTimer = setInterval(() => {
        if (navigator.onLine) {
            loadItems();
            loadNotifications();
            syncOfflineQueue();
        }
        refreshRelativeTimes();
    }, POLL_MS);
}
function stopPoll() {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

// Time helpers
function syncServerClock(serverNowSeconds) {
    const value = Number(serverNowSeconds);
    if (Number.isFinite(value) && value > 0) {
        serverClockOffsetMs = value * 1000 - Date.now();
    }
}

function toEpochMs(value) {
    if (value === null || value === undefined || value === '') return null;

    if (typeof value === 'number' || /^\d+(?:\.\d+)?$/.test(String(value))) {
        const numeric = Number(value);
        return numeric > 100000000000 ? numeric : numeric * 1000;
    }

    let text = String(value).trim();
    if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(text)) {
        text = text.replace(' ', 'T') + 'Z';
    } else if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(text)) {
        text += 'Z';
    }

    const parsed = Date.parse(text);
    return Number.isNaN(parsed) ? null : parsed;
}

function relTime(value) {
    const timestamp = toEpochMs(value);
    if (timestamp === null) return '';

    const seconds = Math.max(0, Math.floor((Date.now() + serverClockOffsetMs - timestamp) / 1000));
    const formatter = new Intl.RelativeTimeFormat(getLanguagePack().locale, { numeric: 'auto' });
    if (seconds < 5) return formatter.format(0, 'second');
    if (seconds < 60) return formatter.format(-seconds, 'second');
    const minutes = Math.floor(seconds / 60);
    if (minutes < 60) return formatter.format(-minutes, 'minute');
    const hours = Math.floor(minutes / 60);
    if (hours < 24) return formatter.format(-hours, 'hour');
    return formatter.format(-Math.floor(hours / 24), 'day');
}

function refreshRelativeTimes() {
    $('.relative-time').each(function () {
        const prefix = $(this).hasClass('act-time') ? '- ' : '';
        $(this).text(prefix + relTime($(this).attr('data-time')));
    });
}

function formatBlockedUntil(value) {
    const timestamp = toEpochMs(value);
    if (timestamp === null) return String(value || '');
    return new Intl.DateTimeFormat(getLanguagePack().locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Asia/Jerusalem'
    }).format(new Date(timestamp));
}

function apiErr(xhr) {
    if (isConnectionFailure(xhr)) return mainText('networkUnavailable');

    let message = '';
    let response = {};
    try {
        response = JSON.parse(xhr.responseText);
        message = String(response.error || response.message || '').trim();
    } catch (error) {
        message = '';
        response = {};
    }

    if (message === 'Too many login attempts') {
        const retryAfter = Math.max(1, Number(response.retry_after) || 0);
        const duration = retryAfter >= 3600
            ? `${Math.ceil(retryAfter / 3600)} ${mainText('hours')}`
            : `${Math.ceil(retryAfter / 60)} ${mainText('minutes')}`;
        return mainText('tooManyAttemptsWithDuration', { duration });
    }

    if (message === 'Invalid credentials' && Number(response.attempts_remaining) > 0 && Number(response.attempts_remaining) <= 3) {
        return mainText('invalidCredentialsRemaining', { remaining: Number(response.attempts_remaining) });
    }

    if (message === 'Account temporarily blocked') {
        const reason = String(response.reason || '').trim();
        const until = response.blocked_until ? formatBlockedUntil(response.blocked_until) : '';
        return mainText('accountBlocked', {
            until: until ? mainText('blockedUntil', { until }) : '',
            reason: reason ? mainText('blockedReason', { reason }) : ''
        });
    }

    const translations = getLanguagePack().apiErrors || {};
    if (translations[message]) return translations[message];
    const englishTranslations = getLanguagePack('en').apiErrors || {};
    if (currentLanguage !== 'he' && englishTranslations[message]) return englishTranslations[message];
    if (message && /[א-ת]/.test(message)) return currentLanguage === 'he' ? message : (englishTranslations[message] || (getLanguagePack().statusErrors || getLanguagePack('en').statusErrors || {})[xhr.status] || getLanguagePack('en').statusErrors.default);
    if (message && currentLanguage !== 'he') return message;

    const statusMessages = getLanguagePack().statusErrors || getLanguagePack('en').statusErrors || {};
    return statusMessages[xhr.status] || statusMessages.default || getLanguagePack('en').statusErrors.default;
}

// Boot
$(function () {
    $('#kitchenCameraModal').appendTo(document.body);
    const params = new URLSearchParams(location.search);
    const inviteToken = params.get('t');
    const recipeShare = params.get('recipe_share');
    const recipeImport = params.get('recipe_import');
    const recipeShareError = params.get('recipe_share_error');

    if (inviteToken) {
        sessionStorage.setItem('pending_invite', inviteToken);
        history.replaceState(null, '', location.pathname);
    }
    if (recipeShare && /^[a-f0-9-]{36}$/i.test(recipeShare)) {
        sessionStorage.setItem('pending_recipe_share', recipeShare.toLowerCase());
        sessionStorage.removeItem('dismissed_recipe_share');
        history.replaceState(null, '', location.pathname);
    }
    if (recipeImport && /^[a-f0-9-]{36}$/i.test(recipeImport)) {
        sessionStorage.setItem('active_recipe_import', recipeImport.toLowerCase());
        sessionStorage.removeItem('dismissed_recipe_import');
        history.replaceState(null, '', location.pathname);
    }
    if (recipeShareError && /^[a-z0-9_:-]{1,80}$/i.test(recipeShareError)) {
        sessionStorage.setItem('recipe_share_error', recipeShareError);
        history.replaceState(null, '', location.pathname);
    }

    applyMainLanguage();
    loadCurrentProfile()
        .done(() => {
            scheduleAppUpdateNotice();
            scheduleBrowserNotificationNotice();
            const recipeShareError = sessionStorage.getItem('recipe_share_error') || '';
            if (recipeShareError) {
                sessionStorage.removeItem('recipe_share_error');
                showRecipeShareError(recipeShareError);
            }
            // Resume unsent actions even when the app starts on the group list.
            syncOfflineQueue();
            if (!redeemPendingInvite()) {
                sessionStorage.removeItem('last_group');
                loadGroups();
            }
        })
        .fail(xhr => {
            const savedId = Number(sessionStorage.getItem(OFFLINE_ID_KEY));
            const lastGroup = JSON.parse(sessionStorage.getItem('last_group') || 'null');
            if (isConnectionFailure(xhr) && savedId > 0 && lastGroup && Number(lastGroup.id) > 0) {
                currentUserId = savedId;
                hasAuthenticatedSession = true;
                const cache = readOfflineStore().groups[String(lastGroup.id)];
                if (cache && Array.isArray(cache.items)) {
                    showItems(lastGroup.id, lastGroup.name, lastGroup.can_rename, lastGroup.can_delete);
                    return;
                }
            }
            showScreen('screenAuth');
        });
});

function redeemPendingInvite() {
    const token = sessionStorage.getItem('pending_invite');
    if (!token) return false;

    sessionStorage.removeItem('pending_invite');
    redeemInviteToken(token);
    return true;
}

let androidAppAnnouncementTimer = null;
let androidAppAnnouncementReturnFocus = null;

function openAndroidAppAnnouncement(trigger) {
    if ($('#androidAppAnnouncementModal').length === 0) return;
    androidAppAnnouncementReturnFocus = trigger instanceof HTMLElement ? trigger : document.activeElement;
    $('#androidAppAnnouncementModal').removeClass('hidden');
    setTimeout(() => $('#btnDownloadAndroidAppAnnouncement').trigger('focus'), 0);
}

function showAndroidAppAnnouncement() {
    androidAppAnnouncementTimer = null;
    if (!hasAuthenticatedSession || isStandaloneApp() || $('#androidAppAnnouncementModal').length === 0) return;
    if (hasSeenNotice(ANDROID_APP_NOTICE_KEY)) return;
    markNoticeSeen(ANDROID_APP_NOTICE_KEY);
    apiCall('POST', '/profile/announcements', { announcement_id: 'android_app_launch_v1' });
    openAndroidAppAnnouncement(document.activeElement);
}

function hideAndroidAppAnnouncement() {
    $('#androidAppAnnouncementModal').addClass('hidden');
    markNoticeSeen(ANDROID_APP_NOTICE_KEY);
    if (hasAuthenticatedSession) apiCall('POST', '/profile/announcements', { announcement_id: 'android_app_launch_v1' });
    if (androidAppAnnouncementReturnFocus instanceof HTMLElement && document.contains(androidAppAnnouncementReturnFocus)) {
        androidAppAnnouncementReturnFocus.focus();
    }
    androidAppAnnouncementReturnFocus = null;
}

function scheduleAndroidAppAnnouncement() {
    if (!hasAuthenticatedSession || isStandaloneApp() || androidAppAnnouncementTimer) return;
    if (hasSeenNotice(ANDROID_APP_NOTICE_KEY)) return;
    apiCall('GET', '/profile/announcements')
        .done(response => {
            if (!response || response.android_app_launch_v1_dismissed) {
                markNoticeSeen(ANDROID_APP_NOTICE_KEY);
                return;
            }
            if (!androidAppAnnouncementTimer && !hasSeenNotice(ANDROID_APP_NOTICE_KEY)) {
                androidAppAnnouncementTimer = setTimeout(showAndroidAppAnnouncement, 900);
            }
        });
}

$('#btnAndroidApp, #btnAndroidAppAuth').on('click', function () {
    openAndroidAppAnnouncement(this);
});
$('#androidAppAnnouncementClose').on('click', hideAndroidAppAnnouncement);
$('#btnDownloadAndroidAppAnnouncement').on('click', () => {
    markNoticeSeen(ANDROID_APP_NOTICE_KEY);
    if (hasAuthenticatedSession) apiCall('POST', '/profile/announcements', { announcement_id: 'android_app_launch_v1' });
});
$('#androidAppAnnouncementModal').on('click', event => {
    if (event.target && event.target.id === 'androidAppAnnouncementModal') hideAndroidAppAnnouncement();
});

 document.addEventListener('keydown', event => {
    if (event.key !== 'Tab') return;
    const overlays = ['imagePreviewModal', 'languageModal', 'profilePasswordModal', 'profileModal'];
    const modal = overlays.map(id => document.getElementById(id)).find(el => el && !el.classList.contains('hidden'));
    if (!modal) return;
    const nodes = [...modal.querySelectorAll('button:not(:disabled), input:not(:disabled), a[href], select')].filter(el => el.getClientRects().length && el.type !== 'hidden');
    if (!nodes.length) return;
    const first = nodes[0], last = nodes[nodes.length - 1];
    if (!modal.contains(document.activeElement) || event.shiftKey && document.activeElement === first || !event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        event.stopImmediatePropagation();
        (event.shiftKey ? last : first).focus();
    }
 }, true);
