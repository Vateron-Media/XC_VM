# <a id="live-streams-and-epg"></a>Прямые трансляции и EPG

**Роль:** Администратор с `add_stream` правами на создание канала, `streams` правами на управление им,
и `epg` для просмотра, `add_epg` для добавления или `epg_edit` для редактирования EPG источников. Торговые посредники могут просматривать
**Телепрограмма** и потоки, если позволяют их разрешения; источник и поток
ниже приведены действия администратора по настройке.

## <a id="add-a-live-stream"></a>Добавьте прямую трансляцию

**Предпосылки:** доступный исходный URL-адрес и, по крайней мере, один потоковый сервер.

1. Откройте **Потоковая передача → Потоки → Добавить поток**. Введите **Название потока** в поле **Подробности**.
2. В поле **Источники** введите URL-адрес источника. Используйте **Добавить строку** для резервного копирования источников и поместите
их в заданном порядке.
3. В поле **Серверы** поместите поток под сервер, который должен его принять. A
сервер, оставшийся под **Не в сети**, не будет запускать поток.
4. Выберите категории и букеты, если подписчики должны найти канал через
эти коллекции. Нажмите **Сохранить**.
5. Откройте **Потоковая передача → Потоки → Управление потоками**. Найдите новую строку, запустите
поток, если он остановлен, и проверьте его статус и **Ошибки потока**, если он остановлен
не выходить в Интернет.

Форма отправляется на `post.php?action=stream`; список потоков и форма редактирования отображаются следующим образом:
отдельные маршруты. Вкладка **EPG** доступна для обычного одноканального потока,
это не массовый импорт. [Меню](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Module/CoreNavbarProvider.php#L204-L225),
[форма](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/stream.php#L69-L105),
[маршрут](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/routes/admin.php#L250-L256).

## <a id="add-an-xmltv-source"></a>Добавьте источник XMLTV

**Предпосылки:** доступный URL-адрес XMLTV или файл и `epg` плюс `add_epg` разрешения.

1. Открыть **Настройка службы → EPG**. В списке отображаются последние обновления каждого источника и
количество каналов.
2. Нажмите **Добавить EPG** в верхней строке. Форма откроется на маршруте `epg`.
Введите **EPG Имя** и **Источник**, затем задайте **Дни, которые нужно сохранить** и **Минутное смещение**
если значения по умолчанию - семь дней и ноль минут - не подходят. Нажмите **Добавь**.

   ![Add EPG button above the source list](images/epg-add-action.png)
   ![Blank Add EPG form with retention and offset defaults](images/epg-add-form.png)

3. Вернитесь к **EPG's** и используйте **Принудительная перезагрузка** в исходном коде. Это запустит фоновый режим
импортируйте; дождитесь завершения, затем обновите страницу и установите флажок **Последнее обновление**
и **Каналы** перед назначением его потоку.

Эта диаграмма объясняет, с чего начинается действие перезагрузки и когда становится виден его результат:

```mermaid
sequenceDiagram
    actor Admin
    participant UI as EPG list page (PHP)
    participant AJAX as EpgAjaxController
    participant Job as cron:epg
    participant DB as EPG tables and cache
    Admin->>UI: Force Reload on one source
    UI->>AJAX: action=epg, sub=reload, epg_id
    AJAX->>Job: Start background process
    AJAX-->>UI: Start result
    Job->>Job: Wait for import lock
    Job->>DB: Import source and rebuild guides
    Admin->>UI: Refresh after job completes
    UI->>DB: Read Last Updated and Channels
```

Успешный ответ AJAX подтверждает, что задание запущено; это не означает, что
руководство уже перестроено. [Обработчик AJAX](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Controllers/Admin/Ajax/EpgAjaxController.php#L36-L59), [запуск и блокировка заданий](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Domain/Epg/EpgReload.php#L9-L40), [импорт и генерация кэша](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Cli/CronJobs/EpgCronJob.php#L48-L113).

[Действие на верхней панели](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Util/Topbar.php#L126),
[разрешение доступа](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Auth/PageAuthorization.php#L153-L165),
[EPG список](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/epgs.php#L20-L67),
[форма](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/epg.php#L25-L80).

## <a id="assign-guide-entries-to-a-channel"></a>Назначение направляющих элементов каналу

1. Откройте **Потоковая передача → Потоки → Управление потоками**, отредактируйте канал и выберите
**EPG**.
2. Используйте **Поиск EPG**, чтобы выбрать одну или несколько точных записей. Их порядок устанавливает
приоритет; более поздние записи заполнят незакрытые временные интервалы. Или воспользуйтесь единственным источником
поля **EPG Источник** и **EPG Идентификатор канала**.
3. Нажмите **Сохранить**. Снова откройте канал и проверьте его руководство в разделе **Телепрограмма**.

Сведения о слияниях источников и точных правилах выбора приведены в разделе
[Объединение EPG источников](../epg-merge.md). [EPG поля формы](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/stream.php#L296-L345).
