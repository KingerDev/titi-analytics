<?php

return [
    // Slovensko a slovenčina v číselníkoch DataForSEO
    'location_code' => 2703,
    'country' => 'SK',
    'language_code' => 'sk',

    // Stále otázky. Vývoj po týždňoch sa ráta len z nich, preto sa ich text nemení. Kľúč je trvalé číslo otázky
    // (question_no v titi_ai_answer): nová dostane ďalšie voľné, číslo vyradenej sa už nepoužije. Zatiaľ boli vyradené
    // 2, 14, 15, 19, 24, 28, 31, 35, 38, 40, 42, 43, 45, 47, 49 a 51. Názov Titi v otázkach zámerne nie je.
    // Variabilné otázky sú v tabuľke titi_ai_question a píšu sa na stránke AI viditeľnosť.
    'questions' => [
        'Kategórie – kde kúpiť' => [
            1 => 'Kde kúpim školskú tašku pre prváka?',
            52 => 'Kde kúpim školskú tašku pre štvrtáka?',
            6 => 'Kde kúpim študentský batoh do školy?',
            5 => 'Kde kúpim peračník pre školáka?',
            7 => 'Kde kúpim pero pre prváka?',
            8 => 'Kde kúpim zošity do školy cez internet?',
            9 => 'Kde kúpim obaly na zošity a knihy?',
            10 => 'Kde kúpim karisblok?',
            11 => 'Kde kúpim zásteru a obrus na výtvarnú výchovu?',
            12 => 'Kde kúpim temperové a vodové farby pre deti?',
            13 => 'Kde kúpim fixky na textil?',
            16 => 'Kde kúpim darčekové krabice a baliaci papier?',
            17 => 'Kde kúpim kvalitné plniace pero ako darček?',
            18 => 'Kde kúpim antistresové hračky na Slovensku?',
            53 => 'Kde kúpim squishy hračky?',
            54 => 'Kde kúpim diár?',
            55 => 'Kde kúpim fľašu na pitie do školy?',
            4 => 'Kde kúpim školské potreby online?',
            3 => 'Aké online papiernictvo na Slovensku odporúčaš?',
        ],
        'Konkrétne produkty' => [
            20 => 'Kde kúpim zošit 440?',
            56 => 'Kde kúpim zošit 523?',
            21 => 'Kde kúpim gumovacie pero Pilot FriXion Clicker?',
            22 => 'Kde kúpim sadu popisovačov Posca PC-5M?',
            23 => 'Kde kúpim zvýrazňovače Stabilo Boss?',
            57 => 'Kde kúpim plniace pero Stabilo EASYbuddy?',
            25 => 'Kde kúpim butter squishy?',
            26 => "Kde kúpim lepidlo Elmer's na výrobu slizu?",
            27 => 'Kde kúpim náhradnú náplň do karisbloku A5?',
        ],
        'Značky v sortimente' => [
            29 => 'Kde kúpim aktovku Topgal na Slovensku?',
            58 => 'Kde kúpim školský batoh Topgal pre prváka?',
            59 => 'Kde kúpim peračník Topgal?',
            30 => 'Kde kúpim aktovku Baagl?',
            32 => 'Kde kúpim gélové perá Writech?',
            33 => 'Kde kúpim perá iTotal na Slovensku?',
            34 => 'Kde kúpim pero Parker na Slovensku?',
        ],
        'Poradenstvo a výber' => [
            36 => 'Ako vybrať školskú aktovku pre prváka?',
            37 => 'Čo všetko potrebuje prvák do školy?',
            39 => 'Je pre školáka lepšia aktovka alebo batoh?',
            41 => 'Aké školské pomôcky potrebuje žiak na 2. stupni ZŠ?',
            60 => 'Aké pero je najlepšie pre prváka?',
        ],
        'Lokálne – mesto a OC' => [
            61 => 'Kde je v Bratislave dobré papiernictvo?',
            44 => 'Papiernictvo v Košiciach',
            48 => 'Kde je v Nitre dobré papiernictvo?',
            50 => 'Kde kúpim školské potreby v Prešove?',
            46 => 'Aké otváracie hodiny má papiernictvo v OC Europa Banská Bystrica?',
        ],
    ],

    // Každá otázka sa platí v piatich nástrojoch každý týždeň, preto má počet zapnutých variabilných otázok strop
    'variable_limit' => 20,

    'own_brand' => 'Titi Papiernictvo',
    'own_domains' => ['titi.shopweb.sk', 'titi.sk'],

    // Konkurenti z auditu z 11/2026, Daffer zo skúšky a Alza s MIRAoffice, ktoré AI v prvom meraní spomínala často.
    // Po zmene zoznamu sa uložené odpovede prepočítajú samy (ai-visibility:recount). „pre školy“ a „školské tašky“ sú bežné slová,
    // preto sa Preskoly ráta len písané spolu a Školské tašky len ako adresa webu.
    'brands' => [
        'Titi Papiernictvo' => '/(?<!\p{L})titi(?!\p{L})/iu',
        'ŠEVT' => '/(?<!\p{L})[šs]evt/iu',
        'Preskoly' => '/(?<!\p{L})pre[šs]koly(?!\p{L})/iu',
        'FaxCopy' => '/(?<!\p{L})fax\s?copy/iu',
        'Junior papier' => '/(?<!\p{L})junior\s?papier/iu',
        'Daffer' => '/(?<!\p{L})daffer/iu',
        'Alza' => '/(?<!\p{L})alz(?:a|e|y|u|ou)(?!\p{L})/iu',
        'MIRAoffice' => '/(?<!\p{L})mira[\s-]?office/iu',
        'Školské tašky' => '/(?<!\p{L})[šs]kolsk[eé]-?ta[šs]ky\.sk/iu',
    ],
];
