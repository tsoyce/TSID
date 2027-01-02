# Выкладка из GitHub Actions

Слияние в `main` → CI (батарея на PHP 8.2 и 8.4 и на боевом движке базы) зелёный → workflow «Выкладка»
(`.github/workflows/deploy.yml`): сборка `build_dist.php` → `check` на сервере
(какая там версия) → архив уходит по SSH → `sso-deploy` делает копию,
накладывает выпуск, выравнивает права, применяет миграции и проверяет живую
установку. Тегов не нужно (с 5.27). Если на сервере уже версия из кода,
выкладка пропускается — значит, выпуск = подъём `SSO_VERSION`. Вручную —
вкладка Actions → «Выкладка» → Run workflow: выкладывает текущий `main`
(только с зелёным CI), галочка «force» — даже ту же версию.
Версию старее серверной прогон не ставит (с 5.51): два слияния подряд проходят
CI не по порядку. Откатить нарочно — тоже «force».

Откат — копия из каталога копий (метка печатается в итоге прогона):
`tar -xzf <копия> -C <каталог над сайтом>`. Хранятся 5 последних (`KEEP_BACKUPS`
в настройках), старые удаляются после удачной выкладки.

Скрипт на сервере сам не обновляется: после правки `sso-deploy.sh` повторить
`install` из раздела ниже.

## Ключ выкладки умеет одно

Ключ GitHub Actions не даёт оболочку на сервере. В `authorized_keys` он стоит с
принудительной командой:

```
command="/usr/local/sbin/sso-deploy",restrict ssh-ed25519 AAAA… github-actions-deploy
```

Что бы ни попросил клиент, запускается только `sso-deploy`, и он понимает две
команды: `check` и `deploy X.Y.Z` (архив — на stdin). `restrict` запрещает
терминал и все пробросы. Утечка ключа не даёт входа на сервер — только
возможность выложить архив, который пройдёт проверку версии.

## Установка на сервер (один раз, от root)

```bash
install -m 755 sso-deploy.sh /usr/local/sbin/sso-deploy
install -m 600 sso-deploy.conf.example /etc/sso-deploy.conf   # и вписать свои значения
ssh-keygen -t ed25519 -N "" -C github-actions-deploy -f deploy_key   # на своей машине
# в /root/.ssh/authorized_keys — строка из deploy_key.pub с префиксом command=…,restrict (см. выше)
SSH_ORIGINAL_COMMAND=check /usr/local/sbin/sso-deploy                # проверка: «связь есть; на сайте X.Y.Z»
```

## Секреты репозитория

Settings → Secrets and variables → Actions → New repository secret:

| Секрет | Что в нём |
|---|---|
| `DEPLOY_SSH_KEY` | закрытый ключ `deploy_key` целиком, с строками BEGIN/END |
| `DEPLOY_TARGET` | `root@адрес-сервера` |
| `DEPLOY_KNOWN_HOSTS` | строка `ssh-keyscan -t ed25519 адрес-сервера` — сверка ключа сервера |

Журнал Actions у публичного репозитория открыт всем: `sso-deploy` не печатает
ни путей, ни домена, ни адресов, а адрес сервера workflow дополнительно маскирует.
