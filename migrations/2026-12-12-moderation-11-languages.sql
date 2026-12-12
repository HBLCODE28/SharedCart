-- SharedCart Content Moderation DB fix & 11-language blocked terms seed
-- Run in phpMyAdmin (SQL tab) on the SharedCart database, or via mysql CLI.
-- What this does:
--   1. Expands blocked_terms.language and moderation_events.language to all 11 app languages.
--   2. Clears the bloated/duplicate rows in blocked_terms (TRUNCATE) so moderation is fast and duplicate-free.
--   3. Inserts a clean, deduplicated set of blocked words across all 11 languages (he, en, zh, hi, es, fr, ar, bn, pt, ru, ur).
--   4. Prints row counts per language at the end so you can verify immediately.

ALTER TABLE blocked_terms
  MODIFY COLUMN language ENUM('he','en','zh','hi','es','fr','ar','bn','pt','ru','ur') NOT NULL;

ALTER TABLE moderation_events
  MODIFY COLUMN language ENUM('he','en','zh','hi','es','fr','ar','bn','pt','ru','ur') NULL;

TRUNCATE TABLE blocked_terms;

INSERT IGNORE INTO blocked_terms (term, normalized_term, language, severity, is_active) VALUES
-- Hebrew (he)
('זונה', 'זונה', 'he', 3, 1),
('שרמוטה', 'שרמוטה', 'he', 3, 1),
('כושי', 'כושי', 'he', 3, 1),
('מפגר', 'מפגר', 'he', 2, 1),
('בן זונה', 'בן זונה', 'he', 3, 1),
('בת זונה', 'בת זונה', 'he', 3, 1),
('מניאק', 'מניאק', 'he', 2, 1),
('נאצי', 'נאצי', 'he', 3, 1),
('כוסאמק', 'כוסאמק', 'he', 3, 1),
('חרא', 'חרא', 'he', 2, 1),
('זין', 'זין', 'he', 3, 1),
('מטומטם', 'מטומטם', 'he', 2, 1),
('דביל', 'דביל', 'he', 2, 1),
('קוקסינל', 'קוקסינל', 'he', 3, 1),
-- English (en)
('fuck', 'fuck', 'en', 3, 1),
('fucking', 'fucking', 'en', 3, 1),
('motherfucker', 'motherfucker', 'en', 3, 1),
('shit', 'shit', 'en', 2, 1),
('bitch', 'bitch', 'en', 3, 1),
('cunt', 'cunt', 'en', 3, 1),
('nigger', 'nigger', 'en', 3, 1),
('kike', 'kike', 'en', 3, 1),
('faggot', 'faggot', 'en', 3, 1),
('retard', 'retard', 'en', 2, 1),
('asshole', 'asshole', 'en', 2, 1),
('whore', 'whore', 'en', 3, 1),
('slut', 'slut', 'en', 3, 1),
('bastard', 'bastard', 'en', 2, 1),
-- Chinese (zh)
('操你妈', '操你妈', 'zh', 3, 1),
('傻逼', '傻逼', 'zh', 3, 1),
('妈的', '妈的', 'zh', 2, 1),
('王八蛋', '王八蛋', 'zh', 2, 1),
('滚蛋', '滚蛋', 'zh', 2, 1),
('婊子', '婊子', 'zh', 3, 1),
('畜生', '畜生', 'zh', 2, 1),
('去死', '去死', 'zh', 3, 1),
-- Hindi (hi)
('बहनचोद', 'बहनचोद', 'hi', 3, 1),
('मादरचोद', 'मादरचोद', 'hi', 3, 1),
('चूतिया', 'चूतिया', 'hi', 3, 1),
('हरामी', 'हरामी', 'hi', 2, 1),
('रंडी', 'रंडी', 'hi', 3, 1),
('कुत्ता', 'कुत्ता', 'hi', 2, 1),
('भोसड़ीके', 'भोसड़ीके', 'hi', 3, 1),
('कमीना', 'कमीना', 'hi', 2, 1),
-- Spanish (es)
('puta', 'puta', 'es', 3, 1),
('hijo de puta', 'hijo de puta', 'es', 3, 1),
('mierda', 'mierda', 'es', 2, 1),
('cabron', 'cabron', 'es', 2, 1),
('pendejo', 'pendejo', 'es', 2, 1),
('gilipollas', 'gilipollas', 'es', 2, 1),
('maricon', 'maricon', 'es', 3, 1),
('zorra', 'zorra', 'es', 3, 1),
-- French (fr)
('putain', 'putain', 'fr', 2, 1),
('salope', 'salope', 'fr', 3, 1),
('connard', 'connard', 'fr', 2, 1),
('encule', 'encule', 'fr', 3, 1),
('merde', 'merde', 'fr', 2, 1),
('fils de pute', 'fils de pute', 'fr', 3, 1),
('batard', 'batard', 'fr', 2, 1),
('fdp', 'fdp', 'fr', 3, 1),
-- Arabic (ar)
('شرموطة', 'شرموطة', 'ar', 3, 1),
('قحبة', 'قحبة', 'ar', 3, 1),
('كس امك', 'كس امك', 'ar', 3, 1),
('ابن الكلب', 'ابن الكلب', 'ar', 3, 1),
('عرص', 'عرص', 'ar', 3, 1),
('خول', 'خول', 'ar', 3, 1),
('متناك', 'متناك', 'ar', 3, 1),
('منيوك', 'منيوك', 'ar', 3, 1),
-- Bengali (bn)
('মাদারচোদ', 'মাদারচোদ', 'bn', 3, 1),
('খানকি', 'খানকি', 'bn', 3, 1),
('চোদা', 'চোদা', 'bn', 3, 1),
('হারামজাদা', 'হারামজাদা', 'bn', 2, 1),
('কুত্তার বাচ্চা', 'কুত্তার বাচ্চা', 'bn', 3, 1),
('বাল', 'বাল', 'bn', 2, 1),
('মাগী', 'মাগী', 'bn', 3, 1),
-- Portuguese (pt)
('porra', 'porra', 'pt', 2, 1),
('caralho', 'caralho', 'pt', 3, 1),
('filho da puta', 'filho da puta', 'pt', 3, 1),
('puta', 'puta', 'pt', 3, 1),
('merda', 'merda', 'pt', 2, 1),
('arrombado', 'arrombado', 'pt', 3, 1),
('viado', 'viado', 'pt', 3, 1),
('desgracado', 'desgracado', 'pt', 2, 1),
-- Russian (ru)
('блядь', 'блядь', 'ru', 3, 1),
('сука', 'сука', 'ru', 3, 1),
('хуй', 'хуй', 'ru', 3, 1),
('пизда', 'пизда', 'ru', 3, 1),
('ебать', 'ебать', 'ru', 3, 1),
('мудак', 'мудак', 'ru', 2, 1),
('пидор', 'пидор', 'ru', 3, 1),
('ублюдок', 'ублюдок', 'ru', 2, 1),
-- Urdu (ur)
('مادرچود', 'مادرچود', 'ur', 3, 1),
('بہن چود', 'بہن چود', 'ur', 3, 1),
('حرامی', 'حرامی', 'ur', 2, 1),
('کمینہ', 'کمینہ', 'ur', 2, 1),
('رنڈی', 'رنڈی', 'ur', 3, 1),
('کتا', 'کتا', 'ur', 2, 1),
('گشتی', 'گشتی', 'ur', 3, 1);

-- Expected result: 11 rows (one per language) with clean unique counts.
SELECT language, COUNT(*) AS terms_count
  FROM blocked_terms
 GROUP BY language
 ORDER BY language;
