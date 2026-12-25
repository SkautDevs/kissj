<?php

declare(strict_types=1);

namespace kissj\Application\migrations\seeds\programmes;

class Korbo3026Programmes
{
    /**
     * @var list<array{name: string, description: string|null, isRequired: bool}>
     */
    public const array SECTIONS = [
        [
            'name' => 'Pohybová',
            'description' => null,
            'isRequired' => false,
        ],
        [
            'name' => 'Tvořivá',
            'description' => null,
            'isRequired' => false,
        ],
        [
            'name' => 'Kulturní',
            'description' => null,
            'isRequired' => false,
        ],
        [
            'name' => 'Přednáška',
            'description' => null,
            'isRequired' => false,
        ],
        [
            'name' => 'Debata',
            'description' => null,
            'isRequired' => false,
        ],
        [
            'name' => 'Jiné',
            'description' => null,
            'isRequired' => false,
        ],
    ];

    /**
     * @var list<array{
     *     name: string,
     *     description: string,
     *     place: string,
     *     start: string,
     *     end: string,
     *     capacity: int|null,
     *     isAutoenrolled: bool,
     *     roles: list<string>,
     *     section: string,
     * }>
     */
    public const array PROGRAMMES = [
        [
            'name' => 'Volejbal',
            'description' => "Pojďme si společně zahrát volejbal.\nKonkrétní časy budeme domlouvat přes Whatsappovou "
                . "skupinu tak aby se nás sešlo vždycky alespoň 8.\nKrom toho proběhne jedna nebo dvě hry pro "
                . "pokročilé",
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-13 00:00:00',
            'end' => '2026-11-13 23:59:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Hennování a zaplétání copánků',
            'description' => "Bereme s sebou hennu a gumičky, které si lze půjčit nebo nás můžete poprosit o tetování "
                . "nebo copánky. Je to aktivita dosti mobilní, takže jí můžeme provozovat během dne a kdekoliv, např. "
                . "při koukání se na hru volejbalu :). Přes WhatsApp skupinu se můžeme dohodnout co a jak. Těšíme se "
                . "na vás :D.\n\nP. S.: aktivita je psaná do pátku, protože Berry odjíždí, ale henna zůstane k "
                . "dispozici, nebojte :))",
            'place' => '',
            'start' => '2026-11-13 00:00:00',
            'end' => '2026-11-15 23:59:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Postavme si Korbo  - v tuto dobu prosím neplánuj jiné aktivity.',
            'description' => 'Čeká nás stavba společných stanů, vyhrazení ploch, rozmístění cedulí, stavba '
                . 'registrace, sociálního zařízení, subjektových stanů a dalších.',
            'place' => '',
            'start' => '2026-11-13 10:00:00',
            'end' => '2026-11-13 16:00:00',
            'capacity' => 30,
            'isAutoenrolled' => true,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Stavba Peca Pizze',
            'description' => "Najdi teepee, najdi stavbu pece na pizzu a můžeš se ucházet o práci! Vsadím se že "
                . "takový dva kýble jílovitýho bláta vyměníme za pizzu.\n\nTaky můžes okoukat stavbu absolutně "
                . "redneck pece na pizzu!",
            'place' => 'Jiné místo - specifikuj',
            'start' => '2026-11-13 16:00:00',
            'end' => '2026-11-13 18:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Speed dating (i pro zadané :D)',
            'description' => "Aby sis rozšířil(a) obzory i nad rámec skupinky, se kterou na Korbo jedeš, přijď se "
                . "seznámit s novými lidmi během speed datingu, který spočívá v krátkých časově ohraničených pokecech "
                . "s lidmi na různá (daná i vlastní) témata.\n\nCílem aktivity není najít sobě spřízněnou duši, ale "
                . "prohodit pár slov s potenciálními novými kamarády. :)\n\nKapacita: neomezená",
            'place' => '',
            'start' => '2026-11-13 20:00:00',
            'end' => '2026-11-13 21:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Riskuj (vědomostní hra na týmy)',
            'description' => "Fun aktivita na odstartování socializace na Korbu a procvičení mozku (irl tam nebude "
                . "nic vědomostně náročnýho).\n\nSkupiny hráčů soutěží proti sobě ve sbírání bodů, které získávají "
                . "odpovídáním na otázky. Tyto otázky jsou rozděleny do několika tématicých kategorií a ještě k tomu "
                . "body odpovídají náročnosti otázky. Každý tým si může vybrat otázky, na které se cítí, může sbírat "
                . "body za lehčí otázky nebo riskovat a jít do těch obtížnějších.",
            'place' => '',
            'start' => '2026-11-13 21:00:00',
            'end' => '2026-11-13 22:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Večerka pro ranní ptáčata',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-13 22:00:00',
            'end' => '2026-11-13 22:15:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Večerka pro noční sovy',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark pro noční sovy',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-13 23:45:00',
            'end' => '2026-11-14 00:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Volejbal',
            'description' => "Pojďme si společně zahrát volejbal.\nKonkrétní časy budeme domlouvat přes Whatsappovou "
                . "skupinu tak aby se nás sešlo vždycky alespoň 8.\nKrom toho proběhne jedna nebo dvě hry pro "
                . "pokročilé",
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-14 00:00:00',
            'end' => '2026-11-14 23:59:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Splutí Orlice 1.0',
            'description' => "Protože máme Orlici co by kamenem dohodil, přivezem lodě (kánoe) a splujeme 10 říčních "
                . "kilometrů z Petroviček do Krňovic. Cestou nás čekají klidné meandry, ale i jeden kamenný stupeň "
                . "pro zpestření!\n\nAktivita má tyto parametry:\n\n- sraz 8:00 u nástěnky\n- musíš být plavec\n- "
                . "zkušenosti s vodou a loděma žádoucí\n- s sebou měj boty na vodu (nebo nějaké náhradní s pevnou "
                . "patou a špičkou) a nějaké oblečení na převlečení\n- budu schopná odvézt autem max 6 dalších lidí, "
                . "pro zajištění dobré dopravy bude potřeba sehnat další auta (pokud máš, dej mi vědět na "
                . "<[odstraněno]>)\n- pokud nebude přát počasí, aktivita neproběhne (toto rozhodnutí padne ještě před "
                . "Korbem) - rozhodující je teplota a déšť",
            'place' => 'Jiné místo - specifikuj',
            'start' => '2026-11-14 08:00:00',
            'end' => '2026-11-14 12:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Matrix',
            'description' => 'Libová fitka, při které se budete cítit jako v castingu na scénu Bullet time. Kdo '
                . 'zůstane ve hře poslední, může si říkat Keanu Reeves.',
            'place' => 'Louka u Mlýna',
            'start' => '2026-11-14 09:00:00',
            'end' => '2026-11-14 10:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Ranní koupání se Sherpou',
            'description' => "Půjdeme se po ránu osvěžit a nabrat nový dech do nového dne. Poslouží k tomu nedaleká "
                . "nádrž Marokánka.\n\nSsebou ručník, možno plavací míč, nebo frisbee, volitelně plavky",
            'place' => 'Nástěnka',
            'start' => '2026-11-14 09:00:00',
            'end' => '2026-11-14 10:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Vzduchovky - střelba',
            'description' => "Pokusíme se dovézt naše krátké a dlouhé vzduchovky (hromové hole, hehe) a na bezpečném "
                . "místě udělat volnou střelbu (a ekologickou olověnou katastrofu). Když budeme mít náladu, zkusíme "
                . "si zasoutěžit v přesnosti!\n\nPřesný místo a čas upřesníme.",
            'place' => 'Louka Lesopark',
            'start' => '2026-11-14 10:00:00',
            'end' => '2026-11-14 11:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Jak si ušít Týpí',
            'description' => "Praktická ukázka (na tee-pee co RK Standy Ptáčka minulé léto ušil) jak se taková věc "
                . "dělá a že to není zas tak těžký. Pokecáme o velikosti a typech tee-pee a co vám při jeho výrobě "
                . "pomůže - kde sehnat rady i materiál + nasdílíme tipy a triky.\nJako bonus můžeme navázat na téma "
                . "skládacích tyčí či stavby:).\n\nAktivita se bude konat přímo u týpí!",
            'place' => 'Jiné místo - specifikuj',
            'start' => '2026-11-14 11:00:00',
            'end' => '2026-11-14 12:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Přednáška',
        ],
        [
            'name' => 'workshop mikroknihy',
            'description' => "Udělejte si autorskou knihu! Můžete si přinést svou oblíbenou dětskou knihu, text, "
                . "povídku, nebo něco, co jste sami napsali. Zkusíte si ilustraci v technice dle výběru, layout, "
                . "knihvazbu a mnoho dalšího, to vše v kapesní podobě. Pro zájemce nadstavba základů typografie "
                . ":)\nMateriál poskytnu, ale kreativitě se meze nekladou, můžete si vzít i vlastní oblíbené "
                . "pomůcky\nčas je orientační, kapacita asi 6 lidí",
            'place' => '',
            'start' => '2026-11-14 11:00:00',
            'end' => '2026-11-14 12:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Slacklajnový workshop',
            'description' => "Ještě nikdy o slacklajnách neslyšel/a nebo už jsi někdy někde párkrát zkoušel/a chodit "
                . "a nemohl/a jsi tomu přijít na kloub?\n\nNebo jsi profík, co nemá problém na lajně dělat všechny "
                . "možný vylomeniny?\n\nPřijď nasát trochu balancu do života! S radostí se ti pokusím předat všechny "
                . "moje tipy a triky jak na to.\n\nU toho ráda posdílím vše co vím o všech možných slacklajnových "
                . "disciplínách a své zážitky z nich.\n\nA pokud to půjde, mám takový praštěný nápad a při jeho "
                . "realizaci (doufám) by se mi hodili nějaké pomocné ruce. :)",
            'place' => '',
            'start' => '2026-11-14 13:00:00',
            'end' => '2026-11-14 14:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Splutí Orlice 2.0',
            'description' => "Protože máme Orlici co by kamenem dohodil, přivezem lodě (kánoe) a (podruhé) splujeme "
                . "10 říčních kilometrů z Petroviček do Krňovic. Cestou nás čekají klidné meandry, ale i jeden "
                . "kamenný stupeň pro zpestření!\n\nAktivita má tyto parametry:\n\n- sraz 13:00 u nástěnky\n- musíš "
                . "být plavec\n- zkušenosti s vodou a loděma žádoucí\n- s sebou měj boty na vodu (nebo nějaké "
                . "náhradní s pevnou patou a špičkou) a nějaké oblečení na převlečení\n- budu schopná odvézt autem "
                . "max 6 dalších lidí, pro zajištění dobré dopravy bude potřeba sehnat další auta (pokud máš, dej mi "
                . "vědět na <[odstraněno]>)\n- pokud nebude přát počasí, aktivita neproběhne (toto rozhodnutí padne "
                . "ještě před Korbem) - rozhodující je teplota a déšť",
            'place' => 'Jiné místo - specifikuj',
            'start' => '2026-11-14 13:00:00',
            'end' => '2026-11-14 17:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Japonská vazba',
            'description' => "Přijďte si zrecyklovat staré sešity pomocí japonské vazby!\nMateriál budu mít, ale "
                . "jestli se Vám doma válí nějaký nedopsaný nebo nevyužitý sešit, určitě ho vezměte s "
                . "sebou.\n\nHotový deníček bude ve formátu A6.",
            'place' => '',
            'start' => '2026-11-14 14:00:00',
            'end' => '2026-11-14 15:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Turnaj ve fofršťouchu',
            'description' => "Uspořádáme turnaj ve fofršťouchu. Co to je?\n\n2 hráči stojí proti sobě a pravou rukou "
                . "se pevně uchopí, přičemž ukazováčky míří proti soupeři.\nCíl: Ukazováčkem se dotknout jakékoli "
                . "části soupeřova těla kromě pravého předloktí. Kdo se dotkne první, vyhrává.\nPovoleno je téměř vše "
                . "v rámci základní bezpečnosti (přetahování, držení druhou rukou apod.) mimo lechtání.\n\nJestli si "
                . "nejste jistí podobou hry, dorazte a počkejte si na názornou ukázku.\n\nRádi bychom ve finále "
                . "uzavírali sázky, jen ještě musíme domyslet o co by se sázelo.\n\nKapacita je teoreticky neomezená. "
                . "Od ní se bude odvíjet délka trvání turnaje.",
            'place' => 'Louka u Mlýna',
            'start' => '2026-11-14 15:00:00',
            'end' => '2026-11-14 16:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Volejbal pokročilé',
            'description' => 'slibovaná hra pro pokročilé',
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-14 15:00:00',
            'end' => '2026-11-14 17:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Vlajkovaná!!!',
            'description' => "Pojďte si zabojovat o týmovou vlajku a pokrást soupeřům jejich!\nNezapomeňte si vzít "
                . "šátek ať máte život do hry, který si budete muset chránit. Čas je orientační a odvíjet se bude dle "
                . "situace a zájmu. Budeme se těšit:)",
            'place' => '',
            'start' => '2026-11-14 16:00:00',
            'end' => '2026-11-14 17:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Náušnice z pet lahví',
            'description' => 'Pojďte si vyrobit náušnice z pet lahví :)',
            'place' => '',
            'start' => '2026-11-14 16:30:00',
            'end' => '2026-11-14 18:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Večerka pro ranní ptáčata',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-14 22:00:00',
            'end' => '2026-11-14 22:15:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Večerka pro noční sovy',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark pro noční sovy',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-14 23:45:00',
            'end' => '2026-11-15 00:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Volejbal',
            'description' => "Pojďme si společně zahrát volejbal.\nKonkrétní časy budeme domlouvat přes Whatsappovou "
                . "skupinu tak aby se nás sešlo vždycky alespoň 8.\nKrom toho proběhne jedna nebo dvě hry pro "
                . "pokročilé",
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-15 00:00:00',
            'end' => '2026-11-15 23:59:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Ranní koupání se Sherpou',
            'description' => "Půjdeme se po ránu osvěžit a nabrat nový dech do nového dne. Poslouží k tomu nedaleká "
                . "nádrž Marokánka.\n\nSsebou ručník, možno plavací míč, nebo frisbee, volitelně plavky",
            'place' => 'Nástěnka',
            'start' => '2026-11-15 09:00:00',
            'end' => '2026-11-15 10:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Masáž zad - workshop',
            'description' => "Najdi si parťáka, s nímž ti nevadí vzájemný fyzický kontakt (při masáži se nevyhneš "
                . "tomu, že se bude někdo dotýkat tebe nebo ty někoho, neasi) a přijďte se naučit se navzájem "
                . "masírovat. (Každopádně budu potřebovat 1-2 figuranty, kteří dostanou masáž jen tak, mrk "
                . "mrk.)\n\nPokud bude pěkně a počasí dovolí se více odhalit, budeme masírovat záda, pokud bude "
                . "chladněji, tak zůstaneme u šíje (krk zezadu a horní část zad).\n\nKapacita neomezená. :)\n\nS "
                . "sebou:\n\n- parťáka\n- karimatku (nenafukovací) nebo nějakou celtu, podložku, abys neležel(a) na "
                . "studeném\n- ručník/mikinu na přikrytí (může se maličko umastit od oleje)",
            'place' => '',
            'start' => '2026-11-15 09:30:00',
            'end' => '2026-11-15 11:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Ahoj, neznáme se?',
            'description' => "Pár her, pár náhodných dvojic, pár trochu zvláštních otázek a možná pár nových lidí, se "
                . "kterými pak strávíš zbytek KORBA.\n\nPřijď si popovídat, prolomit ledy a poznat někoho, s kým "
                . "můžeš zajít na jídlo, zahrát deskovku, vyrazit na další program nebo jen tak posedět.",
            'place' => 'Louka Lesopark',
            'start' => '2026-11-15 10:00:00',
            'end' => '2026-11-15 11:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Lacross',
            'description' => "Na chvíli budeme indiáni a rozdáme si to v solidní partičce Lacrossu! Pálky a tenisák "
                . "dovezeme, ty si přijď zahrát! (neznalým vysvětlíme, natrénujeme)\n\nKyf se vás bude snažit "
                . "přesvědčit k jedné \"víc indiánské\" a kontaktnější hře lacrossu jen v bederních rouškách/trenkách "
                . "(indiánky libovolně) - když ho vybučíte, má smůlu.",
            'place' => 'Louka u Mlýna',
            'start' => '2026-11-15 12:00:00',
            'end' => '2026-11-15 13:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Příprava letních závitků',
            'description' => "Lahodí ti asijská kuchyně? Tak si ždibek přineseme i na Korbo.\n\nLetní závitky jsou "
                . "ultra jednoduché jídlo ze studené kuchyně, můžeš si je přizpůsobit své chuti, udělat si 2 nebo 8 "
                . "podle hladu (a podle surovin :D).\n\nSuroviny (náplň) připravíme společně a pak je i společně "
                . "zamotáme. Aktivita je vhodná pro úplné začátečníky i pro michelinské kuchaře. :)\n\nS sebou:\n\n- "
                . "nůž\n- ešus a vařič (stačí do dvojice/trojice)\n- víčko od ešusu nebo něco, z čeho budeš jíst\n- "
                . "pokud něco nemáš, na místě si nějak poradíme :)",
            'place' => '',
            'start' => '2026-11-15 12:00:00',
            'end' => '2026-11-15 13:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Čajový workshop',
            'description' => 'Víte, proč některé jazyky používají slovo „čaj“ a jiné „té“? A tušíte, jak se z jednoho '
                . 'jediného keře stane buď jemný bílý čaj, ale také silný černý? Přijďte si vypít šálek odpovědí a '
                . 'zjistit, co všechno se skrývá za jednou lístkovou rostlinou!',
            'place' => '',
            'start' => '2026-11-15 14:00:00',
            'end' => '2026-11-15 15:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Volejbal pokročilé',
            'description' => 'slibovaná hra pro pokročilé',
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-15 15:00:00',
            'end' => '2026-11-15 17:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Softball',
            'description' => "Pálka do ruky, míček ve vzduchu a nohy běží!\nVyzkoušej si softball, pořádně odpal, "
                . "proběhni mety a hlavně doufej, že tě míček netrefí dřív, než trefíš ty jeho.\n\nBudeme se těšit!!!",
            'place' => '',
            'start' => '2026-11-15 15:30:00',
            'end' => '2026-11-15 16:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Mexiko Yap: Erasmus, kartely, breaking stereotypes',
            'description' => "6 měsíců na Erasmu v Mexiku: proč jsou tu kartely tak silné? Protesty proti Worldcupu? "
                . "Trošku politiky, ale samozřejmě yap o jídle, cestování, nákladech na život a vše co budete chtít "
                . "vědět :Dd\n\nnos vemos!!",
            'place' => '',
            'start' => '2026-11-15 16:00:00',
            'end' => '2026-11-15 17:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Přednáška',
        ],
        [
            'name' => 'Frisbee (ultimátní!)',
            'description' => "Máme frisbee, máme louku!\nUděláme dvě čáry!\nZahrajeme přátelskou hru frisbee!\n(kdo "
                . "nezná, rychle se naučí)",
            'place' => 'Louka u Mlýna',
            'start' => '2026-11-15 17:00:00',
            'end' => '2026-11-15 18:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Korbo ples',
            'description' => "Ani letos na Korbu nebude chybět příležitost k tanci. Vítáni jsou všichni tanečníci od "
                . "úplných začátečníků až po chronické vymetače plesů.\n\nBudeme tančit předevšímn klasiku a latinu. "
                . "Pro ty, kdo by si potřebovali kroky osvěžit, nebo budou tančit úplně poprvé budu k dispozici. "
                . "Můžeme také okoukat nějaké nové figiury od ostatních párů a vzájemně se obohatit.",
            'place' => 'Jiné místo - specifikuj',
            'start' => '2026-11-15 17:00:00',
            'end' => '2026-11-15 19:00:00',
            'capacity' => 30,
            'isAutoenrolled' => true,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Bezpečí-jak udržujeme my sami akce bezpečné',
            'description' => "Pojďme se společně podívat na to, co tvoří bezpečné prostředí. A proč ho na velkých "
                . "akcích chceme a čím ho můžeme my jako jednotlivci podpořit.\n\nProč jsou na velkých akcích Uši pro "
                . "Duši a co všechno děláme?",
            'place' => '',
            'start' => '2026-11-15 18:00:00',
            'end' => '2026-11-15 19:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Přednáška',
        ],
        [
            'name' => 'Slunovrazi',
            'description' => 'Hra mírně násilná a dobrodružná! Doporučujeme vzít sebou věci na zašpinění a hrát bez '
                . 'brýlí! (Brutalitou mírně méně násilná než-li buldoci)',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-15 21:00:00',
            'end' => '2026-11-15 22:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Večerka pro ranní ptáčata',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-15 22:00:00',
            'end' => '2026-11-15 22:15:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Večerka pro noční sovy',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark pro noční sovy',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-15 23:45:00',
            'end' => '2026-11-16 00:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Volejbal',
            'description' => "Pojďme si společně zahrát volejbal.\nKonkrétní časy budeme domlouvat přes Whatsappovou "
                . "skupinu tak aby se nás sešlo vždycky alespoň 8.\nKrom toho proběhne jedna nebo dvě hry pro "
                . "pokročilé",
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-16 00:00:00',
            'end' => '2026-11-16 23:59:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Ranní koupání se Sherpou',
            'description' => "Půjdeme se po ránu osvěžit a nabrat nový dech do nového dne. Poslouží k tomu nedaleká "
                . "nádrž Marokánka.\n\nSsebou ručník, možno plavací míč, nebo frisbee, volitelně plavky",
            'place' => 'Nástěnka',
            'start' => '2026-11-16 09:00:00',
            'end' => '2026-11-16 10:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Čtení enviromentálních textíků + diskuze',
            'description' => "Sedneme si společně někam k molu, přečteme si pár přípravených textíků o přírodě, a v "
                . "rámci krátké diskuze na ně volně navážeme.\n\nVhodné pro kohokoli, kdo má rád přírodu. Nemusíte "
                . "dokonce ani umět číst.",
            'place' => 'Molo',
            'start' => '2026-11-16 10:00:00',
            'end' => '2026-11-16 11:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Alkohol a jiné návykové látky... proč jsou pro nás tématem',
            'description' => 'Alkohol je v posledních letech tématem v Junáku. Víme všichni proč? Pojďme se o tom '
                . 'bavit... Pokud chceš diskutovat s někým, kdo 5 let pracoval s uživateli návykových látek a '
                . 'dozvědět se o tématu něco víc nebo si jen poslechnout cizí myšlenky, tak zajdi.',
            'place' => '',
            'start' => '2026-11-16 10:00:00',
            'end' => '2026-11-16 11:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Debata',
        ],
        [
            'name' => 'Street magic',
            'description' => "Je čas opět kouzlit na skautské akci! 6. ročník Magie na Korbu nabídne oblíbenou "
                . "pouliční magii. Letos je to 5 let od mého prvního kouzlení na Korbu a zároveň 5 let skautské "
                . "odborky Kouzelník/Kouzelnice.\n\nZ ulice akce se stane jeviště a z vás, účastníků, hlavní postavy "
                . "v situacích, ve kterých se stane něco překvapivého. Žádné složité dekorace a rekvizity, žádní "
                . "figuranti. Jen vy a skautský kouzelník. Moderní magie přichází za vámi.\n\nKouzlit se bude v daném "
                . "čase na různých místech areálu. Začátek je tradičně u nástěnky.\n\nChceš-li, napiš si předem o "
                . "kouzelnický zážitek: IG/FB: [odstraněno]",
            'place' => 'Nástěnka',
            'start' => '2026-11-16 11:00:00',
            'end' => '2026-11-16 15:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Poobědové sudoku',
            'description' => "Chvíle klidu pro všechny, kteří chtějí dát sudoku šanci.\n\nPřijď si na chvíli "
                . "odpočinout a vyčistit hlavu. Případně sdílet pokročilejší taktiky.\n\nSudoku různých obtížností "
                . "budou připravená na místě.",
            'place' => 'Molo',
            'start' => '2026-11-16 13:00:00',
            'end' => '2026-11-16 14:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'časopis Roverský Kmen na Korbu',
            'description' => 'Pro tvorbu časopisu potřebujeme i zpětnou vazbu, protože chceme dělat časopis roverům '
                . 'na míru. Přijď si pokecat s redaktorkou Štikou a editorem Kyblíkem o časopisu a odnes si i '
                . 'zajímavosti o tvorbě časopisu.',
            'place' => 'Molo',
            'start' => '2026-11-16 14:00:00',
            'end' => '2026-11-16 15:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Debata',
        ],
        [
            'name' => 'Japonská vazba 2.0',
            'description' => "Pokud bude materiál dáme druhé kolo.\n\nPřijďte si zrecyklovat staré sešity pomocí "
                . "japonské vazby!\nMateriál budu mít, ale jestli se Vám doma válí nějaký nedopsaný nebo nevyužitý "
                . "sešit, určitě ho vezměte s sebou.\n\nHotový deníček bude ve formátu A6.",
            'place' => '',
            'start' => '2026-11-16 15:00:00',
            'end' => '2026-11-16 16:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'Volejbal pokročilé',
            'description' => 'slibovaná hra pro pokročilé',
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-16 15:00:00',
            'end' => '2026-11-16 17:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Pevnost Boyard',
            'description' => "Zahrej si originální deskovku známé francouzské kultovní televizní gameshow. U této hry "
                . "nebudeš jen sedět. Zažij netradiční úkoly za zvuků originální hudby. Zvítězí tvůj tým a dotkneš se "
                . "legendárního pokladu?\n\nHra je pro 2-4 týmy a jeden tým může tvořit 2-6 hráčů.\n\nSraz u nástěnky.",
            'place' => '',
            'start' => '2026-11-16 16:00:00',
            'end' => '2026-11-16 17:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Diskuze - Co bude s Korbem?',
            'description' => "V posledních 3 letech prošla tahle akce významným vývojem a hodně se toho mění a měnit "
                . "ještě bude.\nKorbo drží krok se zbytkem organizace a zároveň si u toho chce zachovat původní "
                . "myšlenku - to není jednoduchý úkol.\n\nPřijď vyjádřit svůj názor, diskutovat a třeba i porozumět "
                . "některým změnám.\nAť už si zelenáč, nebo na Korbo patříš od začátku, máš čím přispět.\n\nKorbo je "
                . "komunitní projekt a měli by ho utvářet všichni, proto závěr téhle diskuze bude mít nemalý vliv na "
                . "jeho budoucí ročníky.",
            'place' => '',
            'start' => '2026-11-16 17:00:00',
            'end' => '2026-11-16 19:00:00',
            'capacity' => 30,
            'isAutoenrolled' => true,
            'roles' => ['ist'],
            'section' => 'Debata',
        ],
        [
            'name' => 'Zdobení pohorek',
            'description' => 'Máš rád/a, když jsou věci trochu whimsical? Přijď si ozdobit tkaničky svých bot '
                . 'korálky, bavlnkami a přívěsky',
            'place' => '',
            'start' => '2026-11-16 18:30:00',
            'end' => '2026-11-16 19:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Tvořivá',
        ],
        [
            'name' => 'CESTOVATELSKÝ VEČER',
            'description' => "Dobrodružky, dobrodruzi, cestovatelstvo a jiní romantici!\n\nPřijď si poslechnout o "
                . "cestách a dobrodružstvích svých sourozenců, doraž povídat o tom co jsi zažil, pochlub "
                . "se!\n\nProgram:  (přibývá postupně, mění se)\n- 8 dní na hřebeni rumunské Rodnei\n- Víkendovky za "
                . "hranice - Flotila Liberec\n- Od Guatemaly po Panamu\n- Na motorce po hřebenech I-F pohraničí\n- "
                . "Putování za modrou zónou\n-\n-\n\nPro přednášející: Dostaneš 20 minut total, využij je jak chceš - "
                . "záplava fotek, pechakucha, příběhy... Promítačka, plátno, PC, prezentér bude na místě. Hoď to do "
                . "prezentace a tu pošli na <[odstraněno]>. Chceš se poradit? ->piš na [odstraněno] nebo "
                . "[odstraněno]\n\nAž dopovídáme, v užším kroužku bude ideální čas k víc diskusní formě povídání a "
                . "sdílení:).",
            'place' => '',
            'start' => '2026-11-16 19:00:00',
            'end' => '2026-11-16 21:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Večerní mikromagie',
            'description' => "Letošní 6. ročník Magie na Korbu zakončí tradiční Večerní mikromagie. Před 5 lety jsem "
                . "právě tímto programem odstartoval kouzlení na Korbu.\n\nNech se vtáhnout do světa moderní magie, "
                . "zažij čtení myšlenek a vytvoř zázrak ve svých rukou.\n\nZačíná se u nástěnky a dále se bude "
                . "kouzlit tam, kde budou účastníci a světlo.",
            'place' => 'Nástěnka',
            'start' => '2026-11-16 20:00:00',
            'end' => '2026-11-16 22:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Slunovrazi',
            'description' => 'Hra mírně násilná a dobrodružná! Doporučujeme vzít sebou věci na zašpinění a hrát bez '
                . 'brýlí! (Brutalitou mírně méně násilná než-li buldoci)',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-16 21:00:00',
            'end' => '2026-11-16 22:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Večerka pro ranní ptáčata',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-16 22:00:00',
            'end' => '2026-11-16 22:15:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Jiné',
        ],
        [
            'name' => 'Večerka pro noční sovy',
            'description' => 'Společná večerka u ohniště, nebo na louce Lesopark pro noční sovy',
            'place' => 'Louka Lesopark',
            'start' => '2026-11-16 23:45:00',
            'end' => '2026-11-17 00:00:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Kulturní',
        ],
        [
            'name' => 'Volejbal',
            'description' => "Pojďme si společně zahrát volejbal.\nKonkrétní časy budeme domlouvat přes Whatsappovou "
                . "skupinu tak aby se nás sešlo vždycky alespoň 8.\nKrom toho proběhne jedna nebo dvě hry pro "
                . "pokročilé",
            'place' => 'Volejbalové hřiště',
            'start' => '2026-11-17 00:00:00',
            'end' => '2026-11-17 23:59:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
        [
            'name' => 'Ranní koupání se Sherpou',
            'description' => "Půjdeme se po ránu osvěžit a nabrat nový dech do nového dne. Poslouží k tomu nedaleká "
                . "nádrž Marokánka.\n\nSsebou ručník, možno plavací míč, nebo frisbee, volitelně plavky",
            'place' => 'Nástěnka',
            'start' => '2026-11-17 09:00:00',
            'end' => '2026-11-17 10:30:00',
            'capacity' => null,
            'isAutoenrolled' => false,
            'roles' => ['ist'],
            'section' => 'Pohybová',
        ],
    ];
}
