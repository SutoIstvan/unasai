# Баннеры старого сайта → Oberon (UNAS)

API для баннеров у UNAS нет, поэтому их ставят вручную в редакторе шаблона Oberon (элементы главной страницы).
Здесь всё для этого готово: картинки, тексты, новые ссылки и рекомендуемое место.

## Что было на старом сайте

9 баннеров, 8 активных: слайдер из 7 картинок 610×330 и одна вертикальная картинка 250×341 сбоку.
Подпись под каждым слайдом — заголовок, описание и кнопка-ссылка.

## Куда ставить в Oberon

- **`start_banner_big`** (большой слайдер на всю ширину, 1920 px): старые картинки 610×330 для него слишком
  маленькие, будут размытыми. Новые креативы в работу не входят (техзадание, раздел 8). Этот блок лучше
  **выключить** или оставить для будущих баннеров.
- **`start_banner_1` и `start_banner_2`** (по 3 плитки 784×400): сюда 6 основных баннеров.
- **`start_banner_3`** (1 плитка 784×400): вертикальный баннер Oase/Pontec.
- Сейчас во всех этих блоках стоят **демо-баннеры Oberon** («Consectetur amet pratertus», «Vivamus interdum»).
  Их нужно заменить или выключить, в том числе в блоках `start_banner_small*`.

Картинки `NN-…-784x400.jpg` подготовлены под плитку 784×400: старая картинка целиком по центру, по бокам
размытый фон (без обрезки — у многих баннеров текст у самого края). Оригиналы — в папке [eredeti/](eredeti/).

## Баннеры

Ссылки относительные: они работают и на `mala2.unas.hu`, и после переключения на `www.florapack.hu`.
Текст кнопки на старом сайте был пустым (только стрелка) — предлагаю «Részletek».

| # | Блок | Картинка | Заголовок (текст 1) | Описание | Ссылка (кнопка «Részletek») |
|---|---|---|---|---|---|
| 1 | start_banner_1, плитка 1 | [01-oase-filtoclear-784x400.jpg](01-oase-filtoclear-784x400.jpg) | Oase FiltoClear nyomásszűrők legújabb generációja - NEW! | Az Oase a Filtoclear nyomásszűrőket egy teljesen új minőségi szintre emelte - 2024 | `/az-oase-filtoclear-szuro-szettek-digitalis-oc-szivattyut-kaptak-2024` (новость) |
| 2 | start_banner_1, плитка 2 | [02-kartevo-riasztok-784x400.jpg](02-kartevo-riasztok-784x400.jpg) | Kártevő riasztók - csapdák | lakások, kertek, halastavak és nagyüzemi gazdasági területek védelmére | `/kartevo-riasztok-csapdak` |
| 3 | start_banner_1, плитка 3 | [03-oase-aquamax-eco-premium-784x400.jpg](03-oase-aquamax-eco-premium-784x400.jpg) | Oase Aquamax ECO Premium szűrőtápláló és patakszivattyúk | Nálunk jó áron! | `/szuro-taplalo-es-patak-szivattyuk` ¹ |
| 4 | start_banner_2, плитка 1 | [04-husegprogram-784x400.jpg](04-husegprogram-784x400.jpg) | Regisztráljon és gyűjtsön pontokat vásárlással! | Vásároljon kedvezményesen! | `/husegprogram` |
| 5 | start_banner_2, плитка 2 | [05-akcios-termekek-784x400.jpg](05-akcios-termekek-784x400.jpg) | Nyitási akciók! ² | Minőség a kertbe! Növények, márkás tavi eszközök nagy választéka garanciával! | `/shop_artspec.php?artspec=1` (akciós termékek) |
| 6 | start_banner_2, плитка 3 | [06-oase-eco-szivattyuk-egc-784x400.jpg](06-oase-eco-szivattyuk-egc-784x400.jpg) | 2 új ECO szivattyúgeneráció az Oase termékpalettánkban! ² | Egyedül álló technológia - EGC vezérlés | `/digitalis-tavi-eszkozok-egc` |
| 7 | start_banner_3 | [07-oase-pontec-nagyker-784x400.jpg](07-oase-pontec-nagyker-784x400.jpg) | Oase tótechnika - dísztó, úszó és fürdő tó. Magyarországi kis- és nagykereskedés | Florapack | без ссылки (на старом сайте тоже не было) или `/kerti-to` |
| 8 | **не ставить** ³ | [08-ubbink-uszodatechnika-784x400.jpg](08-ubbink-uszodatechnika-784x400.jpg) | Ubbink uszoda technika | Merevfalú medencék, homokszűrők, keringető szivattyúk, medence porszívók - 2019 | — |

¹ Старая ссылка вела на товар Aquamax Eco 8000 Premium (50740), его больше нет. В категории
«Szűrő tápláló és patak szivattyúk» сейчас модели Aquamax Eco Premium.

² Тексты устарели («Nyitási akciók» — 2017, «2 új … szivattyúgeneráció» — 2018). Можно оставить как есть или
заменить, например: «Akciós termékek» / «Oase ECO szivattyúk EGC vezérléssel».

³ Категории бассейнов (`kerti-medencek`) больше нет ни на старом сайте, ни в UNAS — баннеру некуда вести.

## Порядок действий в админке UNAS

1. Открыть редактор шаблона Oberon → главная страница → элемент `start_banner_1`.
2. Для каждой плитки: загрузить картинку из таблицы, текст 1 = заголовок, кнопка = «Részletek» + ссылка.
   Если у плитки есть поле для второго текста — описание. Alt-текст картинки = заголовок.
3. То же для `start_banner_2` и `start_banner_3`.
4. Выключить демо-блоки (`start_banner_big`, `start_banner_small*`), если для них нет своих картинок.
5. Проверить главную на телефоне: плитки 784×400 идут по одной в ряд.

> При переезде на основной магазин баннеры тоже ставятся заново — это часть ручных настроек
> (см. [../UNAS-koltozes.md](../UNAS-koltozes.md), шаг 1).
