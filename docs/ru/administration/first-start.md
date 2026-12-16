# <a id="install-and-first-sign-in"></a>Установка и первый вход в систему

**Роль:** оператор сервера для установки; администратор для веб-настройки.
**Применяется к:** проверенный снимок исходного кода post-tag 2.7.4 на новом ГЛАВНОМ сервере.
Приведенная ниже команда установки позволяет получить последнюю стабильную версию, которая может отличаться
из этого моментального снимка; проверьте версию его панели и доступные настройки перед использованием
шаги, относящиеся к моментальному снимку. Для существующей установки используйте
воспользуйтесь [руководством по миграции](../info/migration_guide.md) или [руководством по обновлению](server-update.md).

## <a id="before-you-start"></a>Прежде чем вы начнете

- Используйте поддерживаемый выпуск Ubuntu или Debian, указанный в [таблице установки проекта](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/README.md#-supported-operating-systems).
- У вас есть root-доступ, а также предполагаемый публичный адрес сервера и широковещательный порт.
- Выделите серверу значение XC_VM: установщик настраивает MariaDB, Nginx, PHP и системные службы.

## <a id="install-main"></a>Установить ГЛАВНЫЙ

На чистом Ubuntu или ГЛАВНОМ сервере Debian загрузите последнюю стабильную версию и
запустите его установщик:

```bash
sudo apt update && sudo apt full-upgrade -y
sudo apt install -y curl wget python3 unzip
latest_version=$(curl -fsSL https://api.github.com/repos/Vateron-Media/XC_VM/releases/latest | grep -m1 '"tag_name":' | cut -d '"' -f 4)
wget "https://github.com/Vateron-Media/XC_VM/releases/download/${latest_version}/XC_VM.zip"
unzip XC_VM.zip
sudo python3 install
```

Это [команды стабильной установки проекта](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/README.md#-quick-install).
Программа установки печатает **Адрес панели управления** и сохраняет **Код доступа администратора** в своем
только для root-прав `credentials.txt` и в `/root/credentials.txt`. Защитите эти файлы;
они также содержат учетные данные базы данных. Код доступа является частью панели управления
URL-адрес, а не пароль для входа в систему. [Источник программы установки](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/install#L2436-L2468)

## <a id="finish-setup-in-the-browser"></a>Завершите настройку в браузере

1. Откройте напечатанный адрес панели, добавив к пути код доступа администратора. В новой панели откроется окно **Установка**.
2. Создайте первую учетную запись администратора. Ее имя пользователя и пароль должны содержать не менее восьми символов. Выберите язык панели, часовой пояс и название в той же форме.
3. Отправьте форму. После успешной первой настройки вы войдете в систему и откроется окно **Приборная панель** (или **Коды доступа** при использовании кода доступа к настройке). [Обработчик настройки](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/setup.php#L31-L120)
4. Откройте **Настройки → Информация**, чтобы проверить версию панели и загруженную версию `xcvm_core`. Для настройки на одном сервере [добавьте образец прямой трансляции](streams-and-epg.md), проверьте его, а затем [создайте тестовую строку](lines.md), прежде чем добавлять средства просмотра или балансировки нагрузки.

Установщик пытается включить Cluster API и MAIN data plane, если расширение поддерживает их; в противном случае установка не прекращается. Проверьте фактическое состояние в разделе **Настройки → Кластер**, прежде чем следовать [руководству по балансировке нагрузки](main-lb-cluster.md). [Запуск установщика](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/install#L2497-L2508)

## <a id="single-server-delivery-without-fanout-or-cluster-api"></a>Односерверная доставка без разветвления или кластерного API

**Роль:** Администратор с правом редактирования настроек. **Предпосылка:** нет API-только load balancer зависит от этого параметра.
На примерах скриншотов показаны элементы управления перед их отключением; данные сервера или учетной записи не отображаются.

1. В поле **Настройки → Кластер** установите для параметра **Новый режим узла** значение `legacy` и выключите параметр **Включить LB API**.

   ![New Node Mode selector set to legacy](images/new-node-mode.png)
   ![Enable LB API switch and Cluster API Port field](images/cluster-api-switch.png)

2. В разделе **Настройки → Потоковая передача** выключите **Доставка по разветвлению**, затем сохраните форму настроек.

   ![Fanout Delivery switch](images/fanout-delivery-switch.png)

3. Снова откройте обе вкладки и убедитесь, что переключатели выключены. Прямые трансляции теперь используют более ранние пути доставки PHP и дисковые пути доставки; на других узлах переключатель демона применяется корневым cron в течение примерно минуты. [Поведение при разветвлении](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Streaming/Fanout/FanoutMode.php#L8-L26)

Если значение сохранения отчетов **В режиме API для новых узлов должен быть включен cluster API**, `New Node Mode` по-прежнему равно `api` или `serve_only`, выберите `legacy` и сохраните оба изменения вместе. Обработчик настроек отклоняет полное сохранение, если параметр кластера не прошел проверку. Запишите полную ошибку, прежде чем изменять какие-либо другие поля. [Проверка](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Core/Cluster/ClusterSettings.php#L178-L187), [обработчик сохранения](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Domain/Server/SettingsService.php#L314-L320)

На этой диаграмме показано, что происходит, когда администратор сохраняет эти параметры:

```mermaid
sequenceDiagram
    actor Admin
    participant UI as Settings form
    participant Save as SettingsService
    participant DB as settings table
    participant Local as MAIN FanoutMode
    participant Cron as Other nodes root cron
    Admin->>UI: Save Cluster and Streaming settings
    UI->>Save: post.php?action=settings
    Save->>Save: Validate Cluster settings
    alt New Node Mode requires disabled API
        Save-->>UI: Error and no settings saved
    else Valid combination
        Save->>DB: Store settings
        Save->>Local: Apply Fanout switch now
        Save-->>UI: Success
        Cron->>DB: Read saved Fanout setting
        Cron->>Cron: Apply switch on its node
    end
```

[Отправка формы](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/settings.php#L3346), [обработчик настроек](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Public/Views/admin/post.php#L1972-L1978), [сохранение и локальное применение](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Domain/Server/SettingsService.php#L305-L390), [хрон узла](https://github.com/Vateron-Media/XC_VM/blob/98cd2d7a36b64255b1cd72d5533e881750cfa48e/src/Cli/CronJobs/RootSignalsCronJob.php#L956-L963).
