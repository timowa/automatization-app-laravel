START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

-- Срез 17 декабря в 15:47 Красноярск (11:47 Москва).
-- Сначала проверить количество и неизменность состава исходных задач.
SELECT UTC_TIMESTAMP() AS checked_utc, COUNT(*) AS tasks, MAX(id) AS last_task,
       COUNT(DISTINCT publication_id) AS plans,
       SUM(status='failed') AS failed, SUM(status='waiting') AS waiting,
       SUM(status='success') AS successes,
       COUNT(DISTINCT IF(status IN ('failed','waiting'),publication_id,NULL)) AS affected,
       SUM(updated_at >= '2026-12-17 11:48:00') AS changed_after
FROM publication_tasks WHERE created_at < '2026-12-17 11:48:00';

WITH affected AS (
    SELECT publication_id,
        GROUP_CONCAT(IF(status='failed',CONCAT(id,':',type),NULL) ORDER BY id) AS failures,
        GROUP_CONCAT(IF(status='waiting',CONCAT(id,'<',dependent_task_id),NULL) ORDER BY id) AS waits,
        GROUP_CONCAT(IF(status='success',id,NULL) ORDER BY id) AS successes,
        SUM(status IN ('waiting','failed') AND (external_id IS NOT NULL OR result IS NOT NULL)) AS check_result
    FROM publication_tasks
    WHERE created_at < '2026-12-17 11:48:00'
    GROUP BY publication_id HAVING SUM(status IN ('failed','waiting'))>0
), accepted AS (
    SELECT s.code, MAX(s.id) AS latest_id FROM offers s
    WHERE s.status IS NOT NULL AND (s.skip_reason IS NULL OR EXISTS (SELECT 1 FROM publications p WHERE p.offer_id=s.id))
    GROUP BY s.code
), photos AS (
    SELECT offer_id, COUNT(*) AS images, SUM(IF(media_id>0,1,0)) AS ready
    FROM offer_images GROUP BY offer_id
)
SELECT p.id AS publication_id, p.channel, p.scenario, DATE(p.created_at) AS created_msk,
       o.id AS snapshot, o.agent_id, o.status, l.id AS latest, l.status AS latest_status,
       l.agent_id AS latest_agent, (o.price<=>l.price) AND (o.stage<=>l.stage) AND
       (o.deal<=>l.deal) AND (o.offer_id<=>l.offer_id) AS same_terms,
       a.failures, a.waits, a.successes, a.check_result,
       COALESCE(i.images,0) AS photos, COALESCE(i.ready,0) AS uploaded,
       (SELECT MAX(n.id) FROM offers n JOIN photos z ON z.offer_id=n.id
          WHERE n.code=o.code AND n.id>o.id AND n.offer_id=o.offer_id AND n.agent_id=o.agent_id
            AND n.status=o.status AND n.price=o.price AND n.stage<=>o.stage AND n.deal=o.deal
            AND n.skip_reason='Дубликат существующего оффера') AS possible_photo_source,
       (SELECT GROUP_CONCAT(DISTINCT v.offer_id ORDER BY v.offer_id) FROM vk_posts v
          JOIN offers b ON b.id=v.offer_id WHERE b.code=o.code AND v.post_id>0) AS vk_post_snapshots,
       (SELECT COUNT(*) FROM vk_products v JOIN offers b ON b.id=v.offer_id
          WHERE b.code=o.code AND v.product_id>0 AND NOT v.is_archived) AS active_products,
       (SELECT GROUP_CONCAT(v.task_id ORDER BY v.task_id) FROM vk_loop_stories v JOIN offers b ON b.id=v.offer_id
          WHERE b.code=o.code AND v.is_active) AS active_loops,
       (SELECT GROUP_CONCAT(t.id ORDER BY t.id) FROM publication_tasks t JOIN publications r ON r.id=t.publication_id
          JOIN offers b ON b.id=r.offer_id WHERE b.code=o.code AND t.type='ok_post' AND t.status='success') AS ok_posts
FROM affected a JOIN publications p ON p.id=a.publication_id JOIN offers o ON o.id=p.offer_id
LEFT JOIN accepted c ON c.code=o.code LEFT JOIN offers l ON l.id=c.latest_id
LEFT JOIN photos i ON i.offer_id=o.id
ORDER BY p.id;

-- Сверка цепочек загрузок только из исходного среза.
-- Любые связи между публикациями, действия в работе и подтверждения отложить для проверки.
WITH RECURSIVE tree AS (
    SELECT t.id AS root, t.publication_id AS original_pub, t.id, t.publication_id,
           t.type, t.status, t.external_id, t.result, t.updated_at,
           CAST(CONCAT(',',t.id,',') AS CHAR(512)) AS path, 0 AS depth
    FROM publication_tasks t
    WHERE t.created_at < '2026-12-17 11:48:00' AND t.type='vk_upload_images' AND t.status='failed'
    UNION ALL
    SELECT r.root, r.original_pub, t.id, t.publication_id, t.type, t.status, t.external_id, t.result, t.updated_at,
           CONCAT(r.path,t.id,','), r.depth+1
    FROM tree r JOIN publication_tasks t ON t.dependent_task_id=r.id
    WHERE r.depth<10 AND LOCATE(CONCAT(',',t.id,','), r.path)=0
)
SELECT r.original_pub, r.root,
       CASE WHEN f.error LIKE '%данные агента%' THEN 'agent'
            WHEN f.error LIKE '%загрузить%изображен%' THEN 'images'
            WHEN r.root IN (247,253) THEN 'attempts'
            ELSE 'check' END AS cause,
       COUNT(*)-1 AS children,
       GROUP_CONCAT(IF(r.depth>0,r.id,NULL) ORDER BY r.id) AS child_ids,
       SUM(r.original_pub<>r.publication_id OR r.depth>=10 OR r.updated_at>='2026-12-17 11:48:00'
          OR (r.depth>0 AND r.status<>'waiting') OR r.external_id IS NOT NULL OR r.result IS NOT NULL) AS exceptions,
       (SELECT COUNT(*) FROM publication_tasks sibling WHERE sibling.publication_id=r.original_pub) AS total_in_plan,
       EXISTS(SELECT 1 FROM vk_posts v WHERE v.offer_id=p.offer_id) AS has_post,
       EXISTS(SELECT 1 FROM vk_products v WHERE v.offer_id=p.offer_id) AS has_product,
       EXISTS(SELECT 1 FROM vk_loop_stories v WHERE v.offer_id=p.offer_id) AS has_loop
FROM tree r JOIN publication_tasks f ON f.id=r.root JOIN publications p ON p.id=r.original_pub
GROUP BY r.original_pub, r.root, f.error, p.offer_id ORDER BY r.root;

-- Контроль потенциальных гонок и истории обработчиков без чтения содержимого очереди.
SELECT (SELECT COUNT(*) FROM jobs) AS in_queue, (SELECT COUNT(*) FROM failed_jobs) AS failed_jobs,
       (SELECT COUNT(*) FROM publication_tasks WHERE status IN ('queued','processing','pending')) AS sending;

-- Проверить, какие ошибки появились после исходного среза. Не смешивать с основной группой.
SELECT publication_id, id, type, status FROM publication_tasks
WHERE created_at >= '2026-12-17 11:48:00' AND status IN ('failed','waiting') ORDER BY id;

ROLLBACK;
