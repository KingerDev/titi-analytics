<?php

return [
    // Slovensko a slovenčina v číselníkoch DataForSEO
    'location_code' => 2703,
    'country' => 'SK',
    'language_code' => 'sk',

    // Otázky sú očíslované od 1 v tomto poradí. Po prvom ostrom meraní ich nemeniť,
    // inak sa mesiace nedajú porovnať. Názov Titi v nich zámerne nie je.
    'questions' => [
        'Kategórie – kde kúpiť' => [
            'Kde kúpim školskú tašku pre prváka?',
            'Kde kúpim kancelárske potreby online na Slovensku?',
            'Aké online papiernictvo na Slovensku odporúčaš?',
            'Kde kúpim školské potreby online?',
            'Kde kúpim peračník pre školáka?',
            'Kde kúpim študentský batoh do školy?',
            'Kde kúpim pero pre prváka?',
            'Kde kúpim zošity do školy cez internet?',
            'Kde kúpim obaly na zošity a knihy?',
            'Kde kúpim karisblok?',
            'Kde kúpim zásteru a obrus na výtvarnú výchovu?',
            'Kde kúpim temperové a vodové farby pre deti?',
            'Kde kúpim fixky na textil?',
            'Kde kúpim skicár na kreslenie?',
            'Kde kúpim kancelársky papier A4?',
            'Kde kúpim darčekové krabice a baliaci papier?',
            'Kde kúpim kvalitné plniace pero ako darček?',
            'Kde kúpim antistresové hračky na Slovensku?',
        ],
        'Konkrétne produkty' => [
            'Kde kúpim zošit 423 so špeciálnou liniatúrou?',
            'Kde kúpim zošit 440?',
            'Kde kúpim gumovacie pero Pilot FriXion Clicker?',
            'Kde kúpim sadu popisovačov Posca PC-5M?',
            'Kde kúpim zvýrazňovače Stabilo Boss?',
            'Kde kúpim pero Stabilo EASYoriginal?',
            'Kde kúpim butter squishy?',
            "Kde kúpim lepidlo Elmer's na výrobu slizu?",
            'Kde kúpim náhradnú náplň do karisbloku A5?',
            'Kde kúpim vedeckú kalkulačku Casio do školy?',
        ],
        'Značky v sortimente' => [
            'Kde kúpim aktovku Topgal na Slovensku?',
            'Kde kúpim aktovku Baagl?',
            'Kde kúpim zápisník Moleskine na Slovensku?',
            'Kde kúpim gélové perá Writech?',
            'Kde kúpim perá iTotal na Slovensku?',
            'Kde kúpim pero Parker na Slovensku?',
            'Kde kúpim plniace pero Lamy na Slovensku?',
        ],
        'Poradenstvo a výber' => [
            'Ako vybrať školskú aktovku pre prváka?',
            'Čo všetko potrebuje prvák do školy?',
            'Koľko by mala vážiť školská aktovka?',
            'Je pre školáka lepšia aktovka alebo batoh?',
            'Mám kúpiť plnený alebo prázdny peračník?',
            'Aké školské pomôcky potrebuje žiak na 2. stupni ZŠ?',
        ],
        'Lokálne – mesto a OC' => [
            'Papiernictvo v Eurovea Bratislava',
            'Papiernictvo v Bory Mall Bratislava',
            'Papiernictvo v Košiciach',
            'Papiernictvo v Auparku Žilina',
            'Aké otváracie hodiny má papiernictvo v OC Europa Banská Bystrica?',
            'Papiernictvo v Trnave v City Arene',
            'Kde je v Nitre dobré papiernictvo?',
            'Papiernictvo v Martine v OC Tulip',
            'Kde kúpim školské potreby v Prešove?',
            'Papiernictvo v Poprade v OC Forum',
        ],
    ],

    'own_brand' => 'Titi Papiernictvo',
    'own_domains' => ['titi.shopweb.sk', 'titi.sk'],

    // Rovnakí konkurenti ako v audite z 11/2026 a Daffer, ktorého AI odporúčala pri skúške. „pre školy“ a „školské tašky“ sú bežné slová,
    // preto sa Preskoly ráta len písané spolu a Školské tašky len ako adresa webu.
    'brands' => [
        'Titi Papiernictvo' => '/(?<!\p{L})titi(?!\p{L})/iu',
        'ŠEVT' => '/(?<!\p{L})[šs]evt/iu',
        'Preskoly' => '/(?<!\p{L})pre[šs]koly(?!\p{L})/iu',
        'FaxCopy' => '/(?<!\p{L})fax\s?copy/iu',
        'Junior papier' => '/(?<!\p{L})junior\s?papier/iu',
        'Daffer' => '/(?<!\p{L})daffer/iu',
        'Školské tašky' => '/(?<!\p{L})[šs]kolsk[eé]-?ta[šs]ky\.sk/iu',
    ],
];
