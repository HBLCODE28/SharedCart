<?php
declare(strict_types=1);

// Pure notification copy: also used when Android displays FCM messages without starting the app.
function normalizePushLanguage(string $language): string {
    $lang = strtolower(explode('-', str_replace('_', '-', trim($language)))[0]);
    return 'iw' === $lang ? 'he' : $lang;
}

function formatItemTakenPushPayload(string $language, string $actorName, string $itemName, int $itemId, int $groupId = 0): array {
    $lang = normalizePushLanguage($language);
    $actor = trim($actorName) !== '' ? trim($actorName) : 'SharedCart';
    $item = trim($itemName);

    $templates = [
        'he' => ['title' => 'סל שיתופי', 'body' => $actor . ' לקח/ה את הפריט שהוספת: ' . $item],
        'en' => ['title' => 'SharedCart', 'body' => $actor . ' picked up the item you added: ' . $item],
        'ar' => ['title' => 'سلة مشتركة', 'body' => $actor . ' أخذ المنتج الذي أضفته: ' . $item],
        'es' => ['title' => 'SharedCart', 'body' => $actor . ' recogió el producto que añadiste: ' . $item],
        'fr' => ['title' => 'SharedCart', 'body' => $actor . ' a pris l’article que vous avez ajouté : ' . $item],
        'pt' => ['title' => 'SharedCart', 'body' => $actor . ' pegou o item que você adicionou: ' . $item],
        'ru' => ['title' => 'SharedCart', 'body' => $actor . ' взял(а) добавленный вами товар: ' . $item],
        'zh' => ['title' => 'SharedCart', 'body' => $actor . ' 已购买你添加的商品：' . $item],
        'hi' => ['title' => 'SharedCart', 'body' => $actor . ' ने आपका जोड़ा आइटम ले लिया: ' . $item],
        'bn' => ['title' => 'SharedCart', 'body' => $actor . ' আপনার যোগ করা পণ্যটি নিয়েছে: ' . $item],
        'ur' => ['title' => 'SharedCart', 'body' => $actor . ' نے آپ کی شامل کردہ شے لے لی: ' . $item],
    ];

    $copy = $templates[$lang] ?? $templates['en'];
    return [
        'title' => $copy['title'],
        'body' => $copy['body'],
        'tag' => 'item-taken-' . $itemId,
        'url' => $groupId > 0 ? '/index.html?group=' . $groupId : '/index.html',
    ];
}

function formatRecipeReadyPushPayload(string $language, string $importId): array {
    $lang = normalizePushLanguage($language);
    $bodies = [
        'he' => 'מרכיבי המתכון מוכנים לבדיקה!',
        'en' => 'Your recipe ingredients are ready for review!',
        'ar' => 'مكونات الوصفة جاهزة للمراجعة!',
        'es' => '¡Los ingredientes de tu receta están listos para revisar!',
        'fr' => 'Les ingrédients de votre recette sont prêts !',
        'pt' => 'Os ingredientes da receita estão prontos para revisão!',
        'ru' => 'Ингредиенты рецепта готовы к проверке!',
        'zh' => '食谱食材已准备好，点击查看！',
        'hi' => 'आपकी रेसिपी सामग्री समीक्षा के लिए तैयार है!',
        'bn' => 'আপনার রেসিপির উপকরণ পর্যালোচনার জন্য প্রস্তুত!',
        'ur' => 'آپ کی ریسیپی کے اجزاء جائزے کے لیے تیار ہیں!',
    ];
    $titles = ['he' => 'סל שיתופי', 'ar' => 'سلة مشتركة'];
    return [
        'title' => $titles[$lang] ?? 'SharedCart',
        'body' => $bodies[$lang] ?? $bodies['en'],
        'tag' => 'recipe-import-' . $importId,
        'url' => '/index.html?recipe_import=' . rawurlencode($importId),
    ];
}

function formatJoinRequestExpiredPushPayload(string $language, string $groupName, int $noticeId): array {
    $lang = normalizePushLanguage($language);
    $group = trim($groupName);

    $templates = [
        'he' => [
            'title' => 'סל שיתופי',
            'body' => '' !== $group
                ? 'בקשת ההצטרפות שלך לקבוצה "' . $group . '" פגה לאחר שבוע ללא אישור.'
                : 'בקשת ההצטרפות שלך לקבוצה פגה לאחר שבוע ללא אישור.',
        ],
        'en' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? 'Your request to join "' . $group . '" expired after 7 days without approval.'
                : 'Your group join request expired after 7 days without approval.',
        ],
        'ar' => [
            'title' => 'سلة مشتركة',
            'body' => '' !== $group
                ? 'انتهت صلاحية طلب انضمامك إلى "' . $group . '" بعد أسبوع دون موافقة.'
                : 'انتهت صلاحية طلب انضمامك إلى المجموعة بعد أسبوع دون موافقة.',
        ],
        'es' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? 'Tu solicitud para unirte a "' . $group . '" caducó tras 7 días sin aprobación.'
                : 'Tu solicitud para unirte al grupo caducó tras 7 días sin aprobación.',
        ],
        'fr' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? 'Votre demande pour rejoindre « ' . $group . ' » a expiré après 7 jours sans approbation.'
                : 'Votre demande pour rejoindre le groupe a expiré après 7 jours sans approbation.',
        ],
        'pt' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? 'Seu pedido para entrar em "' . $group . '" expirou após 7 dias sem aprovação.'
                : 'Seu pedido para entrar no grupo expirou após 7 dias sem aprovação.',
        ],
        'ru' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? 'Ваш запрос на вступление в «' . $group . '» истек через 7 дней без одобрения.'
                : 'Ваш запрос на вступление в группу истек через 7 дней без одобрения.',
        ],
        'zh' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? '你加入「' . $group . '」的申请已超过 7 天未获批准并已过期。'
                : '你的入群申请已超过 7 天未获批准并已过期。',
        ],
        'hi' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? '"' . $group . '" में शामिल होने का आपका अनुरोध 7 दिनों तक स्वीकृति न मिलने पर समाप्त हो गया।'
                : 'समूह में शामिल होने का आपका अनुरोध 7 दिनों तक स्वीकृति न मिलने पर समाप्त हो गया।',
        ],
        'bn' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? '"' . $group . '" গ্রুপে যোগ দেওয়ার আপনার অনুরোধ ৭ দিন অনুমোদন না পাওয়ায় মেয়াদোত্তীর্ণ হয়েছে।'
                : 'গ্রুপে যোগ দেওয়ার আপনার অনুরোধ ৭ দিন অনুমোদন না পাওয়ায় মেয়াদোত্তীর্ণ হয়েছে।',
        ],
        'ur' => [
            'title' => 'SharedCart',
            'body' => '' !== $group
                ? '"' . $group . '" میں شامل ہونے کی آپ کی درخواست 7 دن تک منظوری نہ ملنے پر ختم ہو گئی۔'
                : 'گروپ میں شامل ہونے کی آپ کی درخواست 7 دن تک منظوری نہ ملنے پر ختم ہو گئی۔',
        ],
    ];

    $copy = $templates[$lang] ?? $templates['en'];
    return [
        'title' => $copy['title'],
        'body' => $copy['body'],
        'tag' => 'join-request-expired-' . $noticeId,
        'url' => '/index.html',
    ];
}
