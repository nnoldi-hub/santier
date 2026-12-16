<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TwoFactorSettingsController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ProjectPhaseController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TeamCalendarController;
use App\Http\Controllers\PhaseTeamAssignmentController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskTemplateController;
use App\Http\Controllers\DefectController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\ContractorController;
use App\Http\Controllers\EquipmentController;
use App\Http\Controllers\EquipmentCalendarController;
use App\Http\Controllers\ResourceCalendarController;
use App\Http\Controllers\CostTrackingController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\GanttController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\PublicQuoteController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\BrochureRequestController;
use App\Http\Controllers\ProformaRequestController;
use App\Http\Controllers\PilotInviteController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\WbsController;
use App\Http\Controllers\StageEquipmentController;
use App\Http\Controllers\SiteOrganizationController;
use App\Http\Controllers\DailyBriefingController;
use App\Http\Controllers\QualityCheckController;
use App\Http\Controllers\MaterialInvoiceController;
use App\Http\Controllers\StageReportController;
use App\Http\Controllers\StageTaskController;
use App\Http\Controllers\StageProgressController;
use App\Http\Controllers\ResourceOrderController;
use App\Http\Controllers\MaterialTraceabilityController;
use App\Http\Controllers\EquipmentTraceabilityController;
use App\Http\Controllers\ProjectAiToolsController;
use App\Http\Controllers\AccessAuditLogController;
use App\Http\Controllers\DocumentBrandingController;
use App\Http\Controllers\TenantRoleController;
use App\Http\Controllers\TenantUserController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationCenterController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\SystemAnnouncementController;
use App\Models\AppSetting;
use App\Support\MarketingPricing;
use App\Http\Middleware\EnsureOnboardingCompleted;
use App\Support\AnalyticsTracker;
use Illuminate\Http\Request;
use App\Models\Defect;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function (Request $request) {
    $referralCode = trim((string) $request->query('ref', ''));
    if ($referralCode !== '' && preg_match('/^[a-zA-Z0-9_-]{2,80}$/', $referralCode)) {
        $request->session()->put('affiliate_code', $referralCode);
    }

    AnalyticsTracker::track($request, 'landing_view', [
        'path' => '/',
    ]);

    $platformSettings = AppSetting::allWithDefaults(config('platform.defaults', []));

    return Inertia::render('Welcome', [
        'appName' => $platformSettings['app_name'] ?? config('app.name'),
        'companyName' => $platformSettings['company_name'] ?? config('app.name'),
        'trialDays' => (int) ($platformSettings['trial_days'] ?? 14),
        'supportEmail' => $platformSettings['support_email'] ?? null,
        'salesEmail' => $platformSettings['sales_email'] ?? null,
        'landingVideoUrl' => $platformSettings['landing_video_url'] ?? null,
        'socialLinks' => [
            'facebook' => $platformSettings['social_facebook_url'] ?? null,
            'instagram' => $platformSettings['social_instagram_url'] ?? null,
            'linkedin' => $platformSettings['social_linkedin_url'] ?? null,
            'tiktok' => $platformSettings['social_tiktok_url'] ?? null,
            'youtube' => $platformSettings['social_youtube_url'] ?? null,
        ],
        'plans' => MarketingPricing::plans(),
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register') && (bool) ($platformSettings['public_signup_enabled'] ?? true),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/termeni', fn () => Inertia::render('Legal/Terms'))->name('legal.terms');
Route::get('/confidentialitate', fn () => Inertia::render('Legal/Privacy'))->name('legal.privacy');

Route::post('/demo-request', [PilotInviteController::class, 'storePublic'])
    ->middleware('throttle:6,1')
    ->name('demo-request.store');

Route::post('/brochure-request', [BrochureRequestController::class, 'store'])
    ->middleware('throttle:6,1')
    ->name('brochure-request.store');

Route::post('/proforma-request', [ProformaRequestController::class, 'store'])
    ->middleware('throttle:6,1')
    ->name('proforma-request.store');

Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])->name('cashier.webhook');

Route::get('oferte/{quote}/vizualizare', [PublicQuoteController::class, 'show'])
    ->middleware('signed')
    ->name('public.quotes.show');

Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])->middleware(['auth', 'verified', EnsureOnboardingCompleted::class])->name('dashboard');

Route::middleware('auth')->get('/help', function () {
    return Inertia::render('Help/Index', [
        'gettingStartedSteps' => [
            [
                'title' => '1. Deschide Dashboard-ul',
                'text' => 'Aici vezi riscul zilei, incarcarea pe zi si ce trebuie actionat imediat.',
                'href' => route('dashboard'),
                'cta' => 'Mergi la Dashboard',
            ],
            [
                'title' => '2. Adauga primul proiect',
                'text' => 'Creeaza proiectul, apoi leaga clientul, etapele si bugetul initial.',
                'href' => route('projects.create'),
                'cta' => 'Creeaza proiect',
            ],
            [
                'title' => '3. Planifica executia',
                'text' => 'Completeaza WBS-ul, apoi in fiecare proiect deschide "Organizare Santier" pentru echipe, materiale, utilaje si buget inainte de executie.',
                'href' => route('wbs.index'),
                'cta' => 'Deschide WBS',
            ],
            [
                'title' => '4. Urmareste blocajele',
                'text' => 'Defecte, documente, restante si riscuri apar in zona de atentie de pe Dashboard.',
                'href' => route('defects.index'),
                'cta' => 'Vezi defectele',
            ],
        ],
        'moduleGuides' => [
            [
                'name' => 'Dashboard',
                'summary' => 'Centrul zilnic de comanda: risc, incarcare, calendar operational si linkuri rapide.',
                'route' => route('dashboard'),
                'example' => 'Daca vezi risc mare la utilaje, intri direct pe proiectul sau calendarul utilajelor.',
            ],
            [
                'name' => 'Proiecte + WBS',
                'summary' => 'Structura proiectului, etape, progres si responsabilitati.',
                'route' => route('projects.index'),
                'example' => 'Pornesti cu proiectul, apoi spargi lucrarile in etape si sub-etape.',
            ],
            [
                'name' => 'Organizare Santier',
                'summary' => 'Pregatirea si executia santierului: echipe, subcontractori, materiale, utilaje, logistica, documente, buget si scor de pregatire pe 8 domenii. Personalul are tarif orar si pontaj (ore reale vs estimate), materialele au furnizor din catalog si data de comanda calculata automat din lead-time, iar etapele pot primi un buffer de zile pentru neprevazute.',
                'route' => route('projects.index'),
                'example' => 'Deschizi un proiect, apesi butonul "Organizare Santier" si completezi domeniile pana scorul de pregatire arata verde, apoi aprobi planul. Dupa aprobare, inregistrezi pontaj pe planurile de personal ca sa urmaresti costul real fata de cel estimat.',
            ],
            [
                'name' => 'Planificare',
                'summary' => 'Taskuri, Gantt, calendar de echipe si calendar de utilaje.',
                'route' => route('tasks.index'),
                'example' => 'Daca o echipa sta fara front de lucru, ajustezi taskurile si datele de start.',
            ],
            [
                'name' => 'Resurse',
                'summary' => 'Echipe interne, subcontractori, utilaje, materiale, furnizori si Retetar - normele de consum care alimenteaza devizele automate.',
                'route' => route('teams.index'),
                'example' => 'Verifici cine este alocat pe mai multe proiecte si unde apar supraincarcari.',
            ],
            [
                'name' => 'Furnizori materiale',
                'summary' => 'Catalog de furnizori (nume, contact, telefon, email), legat de materiale, utilaje, facturi de materiale si comenzi de resurse.',
                'route' => route('suppliers.index'),
                'example' => 'Adaugi un furnizor o singura data - dupa aceea il alegi dintr-un dropdown la crearea unui material, utilaj, factura sau comanda, iar numele lui se completeaza automat.',
            ],
            [
                'name' => 'Retetar',
                'summary' => 'Norme de consum pentru o operatie de lucru (ex: zugravit) sau un material compus (ex: beton): cate materiale, cate ore de manopera si utilaje, si cat timp de uscare/intarire e nevoie per unitate.',
                'route' => route('recipes.index'),
                'example' => 'Definesti reteta "Turnare beton" o singura data - dupa aceea, orice deviz generat pentru acel sablon calculeaza automat costul si etapele din ea.',
            ],
            [
                'name' => 'Financiar',
                'summary' => 'Oferte (creare manuala cu sabloane inteligente, sau deviz automat generat direct din reteta unei operatii), documente, facturi materiale, cost tracking si situatii de lucrari.',
                'route' => route('quotes.index'),
                'example' => 'Daca ai cost mare pe o etapa, vezi imediat ce documente o imping peste medie.',
            ],
            [
                'name' => 'Calitate',
                'summary' => 'Defecte, verificari si rapoarte pentru inchiderea lucrarilor.',
                'route' => route('defects.index'),
                'example' => 'Defectele deschise raman in vedere pana sunt inchise si semnate.',
            ],
        ],
        'practicalExamples' => [
            [
                'title' => 'Exemplu: lansezi un proiect nou',
                'steps' => [
                    'Creezi proiectul si legi clientul.',
                    'Adaugi WBS-ul si imparti lucrarea in etape.',
                    'Aloci echipe, subcontractori si utilaje.',
                    'Urmaresti Dashboard-ul pentru risc si incarcare zilnica.',
                ],
                'links' => [
                    ['label' => 'Proiect nou', 'href' => route('projects.create')],
                    ['label' => 'WBS', 'href' => route('wbs.index')],
                    ['label' => 'Echipe', 'href' => route('teams.index')],
                ],
            ],
            [
                'title' => 'Exemplu: planifici o zi aglomerata',
                'steps' => [
                    'Deschizi Dashboard-ul si verifici incarcarea pe zi.',
                    'Filtrezi calendarul pe 7 sau 30 de zile daca ai mai multe alocari.',
                    'Te uiti la riscurile predictive si deschizi detaliile factorilor.',
                    'Mergi direct pe itemul cu problema folosind linkul din calendar.',
                ],
                'links' => [
                    ['label' => 'Dashboard', 'href' => route('dashboard')],
                    ['label' => 'Calendar utilaje', 'href' => route('equipment-calendar.index')],
                    ['label' => 'Calendar echipe', 'href' => route('team-calendar.index')],
                ],
            ],
            [
                'title' => 'Exemplu: tratezi un defect',
                'steps' => [
                    'Inregistrezi defectul imediat ce apare.',
                    'Il asignzi pe proiectul corect si ii pui prioritate.',
                    'Il urmaresti pana cand este rezolvat si verificat.',
                    'Daca sunt mai multe, folosesti pagina de defecte ca lista de actiune.',
                ],
                'links' => [
                    ['label' => 'Defect nou', 'href' => route('defects.create')],
                    ['label' => 'Lista defecte', 'href' => route('defects.index')],
                    ['label' => 'Verificari', 'href' => route('quality-checks.index')],
                ],
            ],
            [
                'title' => 'Exemplu: faci deviz/oferta in 5 minute',
                'steps' => [
                    'Deschizi Oferte/Devize si alegi sablonul canonic potrivit tipului de proiect.',
                    'Completezi cantitatile inteligente si alegi strategia de materiale (cu/fara materiale).',
                    'Verifici cele doua scenarii de pret (fara materiale vs cu materiale plafonate).',
                    'Salvezi oferta, generezi PDF si trimiti direct clientului.',
                ],
                'links' => [
                    ['label' => 'Oferta noua', 'href' => route('quotes.create')],
                    ['label' => 'Lista oferte', 'href' => route('quotes.index')],
                    ['label' => 'Toate documentele', 'href' => route('documents.index')],
                ],
            ],
            [
                'title' => 'Exemplu: generezi un deviz automat dintr-o reteta',
                'steps' => [
                    'Deschizi proiectul si apesi "Deviz automat din dimensiuni".',
                    'Alegi operatia de lucru (sablonul) - daca nu are inca reteta, esti ghidat sa o creezi pe loc.',
                    'Introduci cantitatea de lucrare - costul de materiale, manopera si utilaje se calculeaza automat din reteta.',
                    'Confirmi devizul - se creeaza oferta draft, etapele WBS capata durata reala pe Gantt, iar planurile de personal si utilaje apar automat in Organizare Santier.',
                ],
                'links' => [
                    ['label' => 'Retete', 'href' => route('recipes.index')],
                    ['label' => 'Gantt', 'href' => route('gantt.index')],
                    ['label' => 'Proiectele mele', 'href' => route('projects.index')],
                ],
            ],
            [
                'title' => 'Exemplu: configurezi documente profesionale',
                'steps' => [
                    'Intrii in Documente > Configurare documente.',
                    'Setezi emitentul, logo-ul, culorile si datele companiei.',
                    'Folosesti Preview pentru a verifica aspectul final inainte de salvare.',
                    'Generezi un PDF de test din oferta/document si verifici antetul si datele firmei.',
                ],
                'links' => [
                    ['label' => 'Configurare documente', 'href' => route('documents.branding.index')],
                    ['label' => 'Toate documentele', 'href' => route('documents.index')],
                    ['label' => 'Oferte / Devize', 'href' => route('quotes.index')],
                ],
            ],
            [
                'title' => 'Exemplu: pregatesti santierul inainte de executie',
                'steps' => [
                    'Deschizi proiectul si apesi butonul "Organizare Santier".',
                    'Completezi echipele, subcontractorii, materialele, utilajele, logistica, documentele si bugetul initial - la materiale alegi furnizorul din catalog, iar daca completezi si lead-time-ul, data de comanda se calculeaza automat din data de livrare.',
                    'Verifici in tab-ul Rezumat scorul de pregatire si rezolvi blocajele semnalate.',
                    'Cand totul e pregatit, aprobi planul - se genereaza automat sarcini, comenzi si rezervari pentru executie.',
                ],
                'links' => [
                    ['label' => 'Proiectele mele', 'href' => route('projects.index')],
                    ['label' => 'WBS', 'href' => route('wbs.index')],
                ],
            ],
            [
                'title' => 'Exemplu: urmaresti costul real de manopera pe o etapa',
                'steps' => [
                    'Dupa aprobarea planului, deschizi Organizare Santier, tab-ul de personal.',
                    'Apesi "Pontaj" pe planul echipei care lucreaza si adaugi cate o inregistrare pentru fiecare zi (data + ore lucrate).',
                    'Coloanele "Ore reale" si "Cost real" se actualizeaza automat si compari cu "Ore estimate" / "Cost estimat".',
                    'Daca costul real depaseste estimarea, apare evidentiat cu rosu in tabel si in cardul de buget.',
                ],
                'links' => [
                    ['label' => 'Proiectele mele', 'href' => route('projects.index')],
                    ['label' => 'Calendar echipe', 'href' => route('team-calendar.index')],
                ],
            ],
        ],
        'focusGuides' => [
            [
                'title' => 'Deviz / Oferta: ce completezi obligatoriu',
                'items' => [
                    'Alege proiectul si titlul ofertei.',
                    'Completeaza cantitatile inteligente (mp/buc) pentru calcul automat.',
                    'Verifica marja minima si rezumatul pe etape.',
                    'Decide strategia de materiale: client supplied sau capped allowance.',
                ],
                'href' => route('quotes.create'),
                'cta' => 'Deschide creare oferta',
            ],
            [
                'title' => 'Deviz / Oferta: verificari inainte de trimitere',
                'items' => [
                    'Verifica etapele cu marja sub pragul minim.',
                    'Confirma valorile de materiale plafonate (parchet, gresie, vopsea/glet).',
                    'Compara devizul fara materiale cu cel cu materiale.',
                    'Genereaza PDF-ul final si revizuieste brandingul.',
                ],
                'href' => route('quotes.index'),
                'cta' => 'Vezi ofertele',
            ],
            [
                'title' => 'Configurare documente: ce poti personaliza',
                'items' => [
                    'Emitent document (persoana sau departament).',
                    'Logo companie (URL sau upload).',
                    'Culoare branding aleasa vizual din preseturi.',
                    'Date de contact si adresa afisate in PDF.',
                ],
                'href' => route('documents.branding.index'),
                'cta' => 'Deschide configurare',
            ],
            [
                'title' => 'Reteta: ce completezi',
                'items' => [
                    'Alege tipul de subiect: operatie de lucru sau material compus.',
                    'Adauga materialele necesare (consum per 1 unitate).',
                    'Adauga manopera (rol, ore/unitate, tarif orar) si utilajele (din catalog, ore/unitate).',
                    'Completeaza timpii de uscare/intarire, daca e cazul - influenteaza durata etapei generate.',
                ],
                'href' => route('recipes.create'),
                'cta' => 'Creeaza reteta',
            ],
            [
                'title' => 'Organizare Santier: personal - tarif si pontaj',
                'items' => [
                    'Adaugi un plan de personal cu tarif orar - costul estimat se calculeaza automat din perioada planificata.',
                    'Dupa ce echipa incepe lucrul (chiar si dupa aprobarea planului), apesi "Pontaj" pe rand si inregistrezi orele lucrate zi de zi.',
                    'Coloanele "Ore reale" si "Cost real" se actualizeaza automat si le compari cu estimarea initiala.',
                    'Un badge rosu iti arata cand echipa e suprapusa cu o alta alocare in acelasi interval.',
                ],
                'href' => route('projects.index'),
                'cta' => 'Deschide un proiect',
            ],
        ],
        'faqs' => [
            [
                'question' => 'De unde incep daca nu am mai folosit aplicatia?',
                'answer' => 'Incepe cu Dashboard-ul, apoi adauga un proiect, o etapa si o echipa. Dupa aceea vei vedea calendarul si riscurile.',
            ],
            [
                'question' => 'Cum gasesc rapid ce este blocat azi?',
                'answer' => 'Uita-te la cardul de risc din Dashboard, la incarcarea pe zi si la lista de atentie. Fiecare card are link direct.',
            ],
            [
                'question' => 'Unde vad utilajele si echipele ocupate?',
                'answer' => 'In calendarele dedicate sau in zona de resurse. De acolo poti sari direct pe elementul care trebuie ajustat.',
            ],
            [
                'question' => 'Cum identific o problema financiara?',
                'answer' => 'Deschide documentele, cost tracking si situatiile de lucrari. Daca exista supracost, este vizibil si in Dashboard.',
            ],
            [
                'question' => 'Ce fac daca nu stiu unde se afla o functie?',
                'answer' => 'Deschide Ajutor si urmareste sectiunea de module. Fiecare modul are un exemplu si un link spre pagina lui.',
            ],
            [
                'question' => 'Cum fac rapid doua devize (cu si fara materiale)?',
                'answer' => 'In pagina de oferta selectezi strategia materiale, completezi cantitatile inteligente, apoi verifici in rezumat cele doua scenarii generate automat.',
            ],
            [
                'question' => 'Unde setez emitentul, logo-ul si culorile pentru PDF?',
                'answer' => 'Din Documente > Configurare documente. Acolo ai setarile de branding si preview inainte de salvare.',
            ],
            [
                'question' => 'Ce este "Organizare Santier" si cand il folosesc?',
                'answer' => 'Este pasul de pre-productie dintre WBS si executie: raspunde la "suntem pregatiti sa incepem santierul?" pe 8 domenii (echipe, subcontractori, materiale, utilaje, logistica, documente, buget, rezumat). Il deschizi din pagina proiectului, inainte sa incepi lucrul efectiv.',
            ],
            [
                'question' => 'Ce inseamna scorul de pregatire si cum il cresc?',
                'answer' => 'Scorul (0-100) arata cat de complet e planul pe fiecare domeniu. In tab-ul Rezumat vezi scorul pe fiecare domeniu si o lista de blocaje - rezolvi blocajele (ex: adauga plan de personal, semneaza contractul subcontractorului) ca sa creasca scorul.',
            ],
            [
                'question' => 'Ce se intampla cand aprob planul de organizare?',
                'answer' => 'Editarea planurilor se blocheaza si se genereaza automat elementele reale de executie: sarcini pentru echipe, comenzi de materiale, rezervari de utilaje si alocarea subcontractorilor pe etape. Poti oricand anula aprobarea daca mai trebuie ajustat ceva.',
            ],
            [
                'question' => 'Ce este o Reteta si de ce am nevoie de ea?',
                'answer' => 'O reteta e norma de consum a unei operatii de lucru sau a unui material compus: cate materiale, cate ore de manopera si utilaje, si ce timp de uscare/intarire e nevoie per 1 unitate (mp, mc, ml, buc). Odata definita, alimenteaza automat devizele automate si planurile de personal/utilaje - nu mai introduci aceleasi cifre manual de fiecare data.',
            ],
            [
                'question' => 'Ce legatura are devizul automat cu planurile din Organizare Santier?',
                'answer' => 'Cand confirmi un deviz automat generat dintr-o reteta, se genereaza automat si planuri de personal si utilaje in Organizare Santier (din manopera/utilajele retetei), plus etape WBS cu durata reala pe Gantt. Cand aprobi apoi planul de organizare, acele planuri devin task-uri, comenzi si rezervari reale de executie - devizul si organizarea santierului sunt legate, nu doua fluxuri separate.',
            ],
            [
                'question' => 'Pot exporta planul de organizare pentru echipa sau client?',
                'answer' => 'Da - din pagina Organizare Santier ai butoanele Export PDF si Export XLSX, cu toate cele 8 domenii, scorul de pregatire si sugestiile AI intr-un singur document.',
            ],
            [
                'question' => 'Ce este pontajul si cum il folosesc?',
                'answer' => 'Pontajul e jurnalul de ore reale lucrate pe un plan de personal - apesi "Pontaj" pe rand si adaugi cate o inregistrare (data + ore) pentru fiecare zi. Spre deosebire de restul planului, pontajul ramane deschis si dupa aprobarea planului, pentru ca se completeaza in timpul executiei.',
            ],
            [
                'question' => 'Cum aleg un furnizor pentru un material, utilaj, factura sau comanda?',
                'answer' => 'Din catalogul de Furnizori materiale (Resurse > Furnizori materiale). Odata adaugat acolo, apare intr-un dropdown "Furnizor (catalog)" la crearea/editarea materialului, utilajului, facturii sau comenzii - alegerea lui completeaza automat numele afisat, pe care il poti suprascrie manual daca e un furnizor ocazional.',
            ],
            [
                'question' => 'De ce nu se schimba costul unui plan mai vechi cand modific pretul unui material in catalog?',
                'answer' => 'Pretul (si tariful de furnizor/utilaj) se "inghata" pe planul proiectului chiar in momentul in care il adaugi, nu se recalculeaza live din catalog. Asta inseamna ca o schimbare de pret facuta azi in catalog nu modifica retroactiv bugetul unor proiecte deja planificate sau finalizate.',
            ],
            [
                'question' => 'Ce este bufferul de neprevazute pe o etapa?',
                'answer' => 'Un numar de zile de rezerva, adaugat manual pe o etapa (la editare, langa Data sfarsit), pentru riscuri anticipate. Se vede ca badge "+N zile buffer" in pagina proiectului si in WBS, si ca segment suplimentar pe bara etapei in Gantt - fara sa modifice automat datele altor etape.',
            ],
            [
                'question' => 'Cum se calculeaza automat data de comanda a unui material?',
                'answer' => 'Daca la un plan de material completezi data de livrare planificata si lead-time-ul (zile), data de comanda se calculeaza automat (livrare minus lead-time) atat timp cat nu o completezi tu manual - in caz contrar, valoarea introdusa manual are prioritate.',
            ],
        ],
    ]);
})->name('help.index');

Route::middleware('auth')->group(function () {
    Route::post('impersonation/stop', [ImpersonationController::class, 'stop'])->name('impersonation.stop');
    Route::get('onboarding', [OnboardingController::class, 'show'])->name('onboarding.show');
    Route::post('onboarding/step-1', [OnboardingController::class, 'storeStep1'])->name('onboarding.step1');
    Route::post('onboarding/step-2', [OnboardingController::class, 'storeStep2'])->name('onboarding.step2');
    Route::post('onboarding/step-3', [OnboardingController::class, 'storeStep3'])->name('onboarding.step3');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::patch('/profile/two-factor-authentication', [TwoFactorSettingsController::class, 'update'])->name('two-factor.update');
    Route::patch('notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    Route::middleware([
        EnsureOnboardingCompleted::class,
        'tenant.access',
    ])->group(function () {
        Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('pilot-invites', [PilotInviteController::class, 'index'])->name('pilot-invites.index');
        Route::post('pilot-invites', [PilotInviteController::class, 'store'])->name('pilot-invites.store');
        Route::get('pilot-invites/{pilotInvite}', [PilotInviteController::class, 'show'])->name('pilot-invites.show');
        Route::patch('pilot-invites/{pilotInvite}/status', [PilotInviteController::class, 'updateStatus'])->name('pilot-invites.status');
        Route::post('pilot-invites/{pilotInvite}/actions', [PilotInviteController::class, 'storeAction'])->name('pilot-invites.actions.store');
        Route::patch('pilot-invites/{pilotInvite}/handoff', [PilotInviteController::class, 'markHandoff'])->name('pilot-invites.handoff.update');
        Route::post('pilot-invites/{pilotInvite}/send-invitation', [PilotInviteController::class, 'sendInvitation'])->name('pilot-invites.send-invitation');
        Route::post('pilot-invites/{pilotInvite}/messages', [PilotInviteController::class, 'sendMessage'])->name('pilot-invites.messages.store');

        Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
        Route::get('billing/checkout/{plan}', [BillingController::class, 'checkout'])->name('billing.checkout');
        Route::patch('billing/swap', [BillingController::class, 'swap'])->name('billing.swap');
        Route::patch('billing/cancel', [BillingController::class, 'cancel'])->name('billing.cancel');
        Route::patch('billing/resume', [BillingController::class, 'resume'])->name('billing.resume');
        Route::get('billing/portal', [BillingController::class, 'portal'])->name('billing.portal');

        Route::get('account/users', [TenantUserController::class, 'index'])->name('account.users.index');
        Route::post('account/users/invite', [TenantUserController::class, 'invite'])->name('account.users.invite');
        Route::patch('account/users/{membership}/status', [TenantUserController::class, 'updateStatus'])->name('account.users.status.update');
        Route::patch('account/users/{membership}/role', [TenantUserController::class, 'updateRole'])->name('account.users.role.update');
        Route::post('account/users/{membership}/resend', [TenantUserController::class, 'resend'])->name('account.users.resend');
        Route::delete('account/users/{membership}', [TenantUserController::class, 'destroy'])->name('account.users.destroy');

        Route::get('account/roles', [TenantRoleController::class, 'index'])->name('account.roles.index');
        Route::post('account/roles', [TenantRoleController::class, 'store'])->name('account.roles.store');
        Route::patch('account/roles/{role}', [TenantRoleController::class, 'update'])->name('account.roles.update');
        Route::delete('account/roles/{role}', [TenantRoleController::class, 'destroy'])->name('account.roles.destroy');
        Route::get('account/firme', [\App\Http\Controllers\TenantCompanyController::class, 'index'])->name('account.companies.index');
        Route::post('account/firme', [\App\Http\Controllers\TenantCompanyController::class, 'store'])->name('account.companies.store');
        Route::delete('account/firme/{company}', [\App\Http\Controllers\TenantCompanyController::class, 'destroy'])->name('account.companies.destroy');
        Route::get('account/audit', [AccessAuditLogController::class, 'index'])->name('account.audit.index');
        Route::get('account/audit/export', [AccessAuditLogController::class, 'exportCsv'])->name('account.audit.export');
        Route::get('account/istoric', [\App\Http\Controllers\ChangeHistoryController::class, 'index'])->name('account.history.index');
        Route::get('account/notifications', [NotificationCenterController::class, 'index'])->name('account.notifications.index');

        Route::middleware('platform.admin')->group(function () {
            Route::get('admin', [AdminController::class, 'index'])->name('admin.index');
            Route::get('admin/billing', [AdminController::class, 'billingOverview'])->name('admin.billing.index');
            Route::get('admin/affiliates', [AdminController::class, 'affiliateOverview'])->name('admin.affiliates.index');
            Route::get('admin/announcements', [SystemAnnouncementController::class, 'index'])->name('admin.announcements.index');
            Route::post('admin/announcements', [SystemAnnouncementController::class, 'store'])->name('admin.announcements.store');
            Route::patch('admin/announcements/{announcement}', [SystemAnnouncementController::class, 'update'])->name('admin.announcements.update');
            Route::delete('admin/announcements/{announcement}', [SystemAnnouncementController::class, 'destroy'])->name('admin.announcements.destroy');
            Route::get('admin/commercial-dashboard', [AdminController::class, 'commercialDashboard'])->name('admin.commercial-dashboard.index');
            Route::get('admin/commercial-dashboard/export', [AdminController::class, 'exportCommercialCsv'])->name('admin.commercial-dashboard.export');
            Route::get('admin/commercial-dashboard/export-xlsx', [AdminController::class, 'exportCommercialXlsx'])->name('admin.commercial-dashboard.export-xlsx');
            Route::get('admin/tenants', [AdminController::class, 'tenantsIndex'])->name('admin.tenants.index');
            Route::get('admin/tenants/{tenant}/activity', [AdminController::class, 'tenantActivity'])->name('admin.tenants.activity');
            Route::patch('admin/tenants/{tenant}/commercial', [AdminController::class, 'updateTenantCommercial'])->name('admin.tenants.commercial.update');
            Route::post('admin/tenants/{tenant}/suspend', [AdminController::class, 'suspendTenant'])->name('admin.tenants.suspend');
            Route::post('admin/tenants/{tenant}/schedule-deletion', [AdminController::class, 'scheduleTenantDeletion'])->name('admin.tenants.schedule-deletion');
            Route::post('admin/tenants/{tenant}/anonymize', [AdminController::class, 'anonymizeTenant'])->name('admin.tenants.anonymize');
            Route::post('admin/tenants/{tenant}/pilot-invite', [PilotInviteController::class, 'storeFromTenant'])->name('admin.tenants.pilot-invite.store');
            Route::patch('admin/settings', [AdminController::class, 'updateSettings'])->name('admin.settings.update');
            Route::patch('admin/users/{user}/subscription', [AdminController::class, 'updateSubscription'])->name('admin.users.subscription.update');
            Route::get('admin/proforma-requests', [ProformaRequestController::class, 'adminIndex'])->name('admin.proforma-requests.index');
            Route::patch('admin/proforma-requests/{proformaRequest}/mark-paid', [ProformaRequestController::class, 'markPaid'])->name('admin.proforma-requests.mark-paid');
            Route::post('admin/impersonation/{user}', [ImpersonationController::class, 'start'])->name('admin.impersonation.start');
        });

        // Proiecte & Clienti
        Route::resource('projects', ProjectController::class)
            ->middlewareFor(['index', 'show'], 'permission:projects.view')
            ->middlewareFor(['create', 'store'], 'permission:projects.create')
            ->middlewareFor(['edit', 'update'], 'permission:projects.edit')
            ->middlewareFor(['destroy'], 'permission:projects.delete');
        Route::get('projects/{project}/buget', [\App\Http\Controllers\ProjectBudgetController::class, 'show'])->name('projects.budget.show');
        Route::get('projects/{project}/buget/import', [\App\Http\Controllers\BudgetImportController::class, 'show'])->name('projects.budget.import.show');
        Route::get('projects/{project}/buget/import/sablon', [\App\Http\Controllers\BudgetImportController::class, 'template'])->name('projects.budget.import.template');
        Route::post('projects/{project}/buget/import', [\App\Http\Controllers\BudgetImportController::class, 'upload'])->name('projects.budget.import.upload');
        Route::post('projects/{project}/buget/import/confirma', [\App\Http\Controllers\BudgetImportController::class, 'store'])->name('projects.budget.import.store');
        Route::post('projects/{project}/buget/din-oferta', [\App\Http\Controllers\ProjectBudgetController::class, 'generateFromQuote'])->name('projects.budget.generate');
        Route::post('projects/{project}/buget/linii', [\App\Http\Controllers\ProjectBudgetController::class, 'storeLine'])->name('projects.budget.lines.store');
        Route::patch('projects/{project}/buget/linii/{line}', [\App\Http\Controllers\ProjectBudgetController::class, 'updateLine'])->name('projects.budget.lines.update');
        Route::delete('projects/{project}/buget/linii/{line}', [\App\Http\Controllers\ProjectBudgetController::class, 'destroyLine'])->name('projects.budget.lines.destroy');
        Route::patch('projects/{project}/buget/subcontractori/{contractor}', [\App\Http\Controllers\ProjectBudgetController::class, 'updateContractValue'])->whereNumber('contractor')->name('projects.budget.contractors.update');
        Route::post('projects/{project}/buget/versiuni/{budget}/activeaza', [\App\Http\Controllers\ProjectBudgetController::class, 'activateVersion'])->name('projects.budget.versions.activate');
        Route::get('wbs', [WbsController::class, 'index'])->name('wbs.index');
        Route::patch('wbs/phases/{phase}', [WbsController::class, 'updatePhase'])->name('wbs.phases.update');
        Route::resource('clients', ClientController::class);
        Route::post('clients/quick-create', [ClientController::class, 'quickCreate'])->name('clients.quick-create');
        Route::get('gantt', [GanttController::class, 'index'])->middleware('plan:gantt')->name('gantt.index');
        Route::resource('tasks', TaskController::class)->except('show');
        Route::post('task-templates/quick-create', [TaskTemplateController::class, 'quickCreate'])->name('task-templates.quick-create');
        Route::resource('teams', TeamController::class);
        Route::get('team-calendar', [TeamCalendarController::class, 'index'])->name('team-calendar.index');
        Route::get('equipment-calendar', [EquipmentCalendarController::class, 'index'])->name('equipment-calendar.index');
        Route::get('resource-calendar', [ResourceCalendarController::class, 'index'])->name('resource-calendar.index');
        Route::resource('contractors', ContractorController::class)->except('show');
        Route::resource('equipment', EquipmentController::class)->except('show');
        Route::get('trasabilitate-utilaje', [EquipmentTraceabilityController::class, 'index'])->name('trasabilitate-utilaje.index');
        Route::resource('resource-orders', ResourceOrderController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
        Route::patch('resource-orders/{resource_order}/confirmations', [ResourceOrderController::class, 'updateConfirmation'])->name('resource-orders.confirmations.update');
        Route::post('resource-orders/{resource_order}/documents', [ResourceOrderController::class, 'storeDocument'])->name('resource-orders.documents.store');
        Route::delete('resource-orders/{resource_order}/documents/{resource_document_link}', [ResourceOrderController::class, 'destroyDocument'])->name('resource-orders.documents.destroy');
        Route::get('trasabilitate-materiale', [MaterialTraceabilityController::class, 'index'])->name('trasabilitate-materiale.index');
        Route::resource('documents', DocumentController::class)->except('show');
        Route::middleware('plan:document_branding')->group(function () {
            Route::get('documente/configurare', [DocumentBrandingController::class, 'index'])->name('documents.branding.index');
            Route::patch('documente/configurare', [DocumentBrandingController::class, 'update'])->name('documents.branding.update');
        });
        Route::resource('stage-reports', StageReportController::class)->except('show');
        Route::get('situatii-de-lucrari', [StageReportController::class, 'index'])->name('situatii-lucrari.index');
        Route::resource('stage-tasks', StageTaskController::class)->except('show');
        Route::get('documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
        Route::get('documents/{document}/pdf', [DocumentController::class, 'pdf'])->name('documents.pdf');
        Route::get('procese-verbale', [DocumentController::class, 'index'])->name('procese-verbale.index');
        Route::get('documente-subcontractori', [ContractorController::class, 'subcontractors'])->name('documente-subcontractori.index');
        Route::get('cost-tracking', [CostTrackingController::class, 'index'])->name('cost-tracking.index');
        Route::get('cost-tracking/{project}', [CostTrackingController::class, 'show'])->name('cost-tracking.show');
        Route::get('santiere', [\App\Http\Controllers\ProjectGroupController::class, 'index'])->name('project-groups.index');
        Route::post('santiere', [\App\Http\Controllers\ProjectGroupController::class, 'store'])->name('project-groups.store');
        Route::get('santiere/{group}', [\App\Http\Controllers\ProjectGroupController::class, 'show'])->name('project-groups.show');
        Route::patch('santiere/{group}', [\App\Http\Controllers\ProjectGroupController::class, 'update'])->name('project-groups.update');
        Route::delete('santiere/{group}', [\App\Http\Controllers\ProjectGroupController::class, 'destroy'])->name('project-groups.destroy');
        Route::post('santiere/{group}/proiecte', [\App\Http\Controllers\ProjectGroupController::class, 'attach'])->name('project-groups.projects.attach');
        Route::delete('santiere/{group}/proiecte/{project}', [\App\Http\Controllers\ProjectGroupController::class, 'detach'])->name('project-groups.projects.detach');
        Route::patch('santiere/{group}/coduri', [\App\Http\Controllers\ProjectGroupController::class, 'updateCodes'])->name('project-groups.codes.update');
        Route::post('santiere/{group}/chei', [\App\Http\Controllers\ProjectGroupController::class, 'storeKey'])->name('project-groups.keys.store');
        Route::patch('santiere/{group}/chei/{key}', [\App\Http\Controllers\ProjectGroupController::class, 'updateKey'])->name('project-groups.keys.update');
        Route::delete('santiere/{group}/chei/{key}', [\App\Http\Controllers\ProjectGroupController::class, 'destroyKey'])->name('project-groups.keys.destroy');
        Route::get('projects/{project}/autorizare', [\App\Http\Controllers\PermitController::class, 'project'])->name('permits.project');
        Route::post('projects/{project}/autorizare/porneste', [\App\Http\Controllers\PermitController::class, 'startProject'])->name('permits.project.start');
        Route::get('santiere/{group}/autorizare', [\App\Http\Controllers\PermitController::class, 'group'])->name('permits.group');
        Route::post('santiere/{group}/autorizare/porneste', [\App\Http\Controllers\PermitController::class, 'startGroup'])->name('permits.group.start');
        Route::post('autorizare/acte', [\App\Http\Controllers\PermitController::class, 'store'])->name('permits.items.store');
        Route::patch('autorizare/acte/{item}', [\App\Http\Controllers\PermitController::class, 'update'])->name('permits.items.update');
        Route::delete('autorizare/acte/{item}', [\App\Http\Controllers\PermitController::class, 'destroy'])->name('permits.items.destroy');
        Route::post('autorizare/buget', [\App\Http\Controllers\PermitController::class, 'budget'])->name('permits.budget');
        Route::get('santiere/{group}/oferte-constructori', [\App\Http\Controllers\ContractorOfferController::class, 'group'])->name('contractor-offers.group');
        Route::get('projects/{project}/oferte-constructori', [\App\Http\Controllers\ContractorOfferController::class, 'project'])->name('contractor-offers.project');
        Route::patch('santiere/{group}/reper', [\App\Http\Controllers\ContractorOfferController::class, 'benchmarkGroup'])->name('contractor-offers.benchmark.group');
        Route::patch('projects/{project}/reper', [\App\Http\Controllers\ContractorOfferController::class, 'benchmarkProject'])->name('contractor-offers.benchmark.project');
        Route::post('oferte-constructori', [\App\Http\Controllers\ContractorOfferController::class, 'store'])->name('contractor-offers.store');
        Route::post('oferte-constructori/{offer}', [\App\Http\Controllers\ContractorOfferController::class, 'update'])->name('contractor-offers.update');
        Route::delete('oferte-constructori/{offer}', [\App\Http\Controllers\ContractorOfferController::class, 'destroy'])->name('contractor-offers.destroy');
        Route::post('oferte-constructori/{offer}/accepta', [\App\Http\Controllers\ContractorOfferController::class, 'accept'])->name('contractor-offers.accept');
        Route::post('oferte-constructori/{offer}/retrage', [\App\Http\Controllers\ContractorOfferController::class, 'withdraw'])->name('contractor-offers.withdraw');
        Route::post('oferte-constructori/{offer}/respinge', [\App\Http\Controllers\ContractorOfferController::class, 'reject'])->name('contractor-offers.reject');
        Route::post('oferte-constructori/{offer}/acte-aditionale', [\App\Http\Controllers\ContractorOfferController::class, 'storeAmendment'])->name('contractor-offers.amendments.store');
        Route::delete('oferte-constructori/acte-aditionale/{amendment}', [\App\Http\Controllers\ContractorOfferController::class, 'destroyAmendment'])->name('contractor-offers.amendments.destroy');
        Route::post('oferte-constructori/{offer}/facturi', [\App\Http\Controllers\ContractorOfferController::class, 'link'])->name('contractor-offers.link');
        Route::get('oferte-constructori/{offer}/fisier', [\App\Http\Controllers\ContractorOfferController::class, 'file'])->name('contractor-offers.file');
        Route::post('costuri/imparte', [\App\Http\Controllers\CostAllocationController::class, 'store'])->name('cost-allocations.store');
        Route::delete('costuri/imparte', [\App\Http\Controllers\CostAllocationController::class, 'destroy'])->name('cost-allocations.destroy');
        Route::get('cheltuieli', [\App\Http\Controllers\ExpenseController::class, 'index'])->name('expenses.index');
        Route::post('cheltuieli', [\App\Http\Controllers\ExpenseController::class, 'store'])->name('expenses.store');
        Route::delete('cheltuieli/{expense}', [\App\Http\Controllers\ExpenseController::class, 'destroy'])->name('expenses.destroy');
        Route::get('cheltuieli/{expense}/document', [\App\Http\Controllers\ExpenseController::class, 'file'])->name('expenses.file');
        Route::get('santier-azi', [\App\Http\Controllers\SiteTodayController::class, 'index'])->name('site-today.index');
        Route::get('projects/{project}/azi', [\App\Http\Controllers\SiteTodayController::class, 'show'])->name('site-today.show');
        Route::post('projects/{project}/azi/pontaj', [\App\Http\Controllers\SiteTodayController::class, 'storeTimesheet'])->name('site-today.timesheet');
        Route::get('projects/{project}/stoc', [\App\Http\Controllers\SiteStockController::class, 'show'])->name('projects.stock.show');
        Route::post('projects/{project}/stoc/consum', [\App\Http\Controllers\SiteStockController::class, 'consume'])->name('projects.stock.consume');
        Route::post('projects/{project}/stoc/miscare', [\App\Http\Controllers\SiteStockController::class, 'move'])->name('projects.stock.move');
        Route::delete('projects/{project}/stoc/{movement}', [\App\Http\Controllers\SiteStockController::class, 'destroy'])->name('projects.stock.destroy');
        Route::post('cost-tracking/{project}/costuri/{entry}/etapa', [CostTrackingController::class, 'assignPhase'])->name('cost-tracking.entries.phase');
        Route::get('stage-progress', [StageProgressController::class, 'index'])->name('stage-progress.index');
        Route::resource('defects', DefectController::class)->except('show');
        Route::get('defects/report', [DefectController::class, 'projectReport'])->name('defects.report');
        Route::get('defects/{defect}/pdf', [DefectController::class, 'pdf'])->name('defects.pdf');
        Route::delete('defects/{defect}/photos/{defect_photo}', [DefectController::class, 'destroyPhoto'])->name('defects.photos.destroy');
        Route::resource('quality-checks', QualityCheckController::class)->except('show');
        Route::get('quality-checks/{quality_check}/pdf', [QualityCheckController::class, 'pdf'])->name('quality-checks.pdf');
        Route::get('quality-checks/report', [QualityCheckController::class, 'projectReport'])->name('quality-checks.report');
        Route::delete('quality-checks/{quality_check}/photos/{quality_check_photo}', [QualityCheckController::class, 'destroyPhoto'])->name('quality-checks.photos.destroy');
        Route::get('rapoarte-calitate', [QualityCheckController::class, 'index'])->name('rapoarte-calitate.index');
        Route::resource('materials', MaterialController::class)->except('show');
        Route::post('materials/quick-create', [MaterialController::class, 'quickCreate'])->name('materials.quick-create');
        Route::resource('suppliers', SupplierController::class)->except('show');
        Route::resource('recipes', RecipeController::class)->except('show');
        Route::post('recipes/quick-create', [RecipeController::class, 'quickCreate'])->name('recipes.quick-create');
        Route::resource('quotes', QuoteController::class)->except('show')
            ->middlewareFor(['index'], 'permission:quotes.view')
            ->middlewareFor(['create', 'store'], 'permission:quotes.create')
            ->middlewareFor(['edit', 'update'], 'permission:quotes.edit')
            ->middlewareFor(['destroy'], 'permission:quotes.delete');
        Route::get('quotes/{quote}/pdf', [QuoteController::class, 'pdf'])->middleware('permission:quotes.view')->name('quotes.pdf');
        Route::patch('quotes/{quote}/accept', [QuoteController::class, 'accept'])->middleware('permission:quotes.approve')->name('quotes.accept');
        Route::patch('quotes/{quote}/send', [QuoteController::class, 'send'])->middleware('permission:quotes.edit')->name('quotes.send');
        Route::patch('quotes/{quote}/approve-internally', [QuoteController::class, 'approveInternally'])
            ->middleware(['permission:quotes.internal_approve', 'plan:document_approvals'])
            ->name('quotes.approve-internally');
        Route::patch('quotes/{quote}/unapprove-internally', [QuoteController::class, 'unapproveInternally'])
            ->middleware(['permission:quotes.internal_approve', 'plan:document_approvals'])
            ->name('quotes.unapprove-internally');
        Route::post('quotes/{quote}/convert', [QuoteController::class, 'convertToProject'])->middleware('permission:quotes.edit|projects.create')->name('quotes.convert');
        Route::post('quotes/{quote}/template', [QuoteController::class, 'saveAsTemplate'])->middleware('permission:quotes.create|quotes.edit')->name('quotes.template.store');
        Route::get('material-invoices/export-contabil', [\App\Http\Controllers\AccountantExportController::class, 'download'])->name('material-invoices.accountant-export');
        Route::get('start', [\App\Http\Controllers\CostStartController::class, 'index'])->name('start.index');
        Route::post('start/incarca', [\App\Http\Controllers\CostStartController::class, 'upload'])->name('start.upload');
        Route::post('start/santiere', [\App\Http\Controllers\CostStartController::class, 'projects'])->name('start.projects');
        Route::post('start/aloca', [\App\Http\Controllers\CostStartController::class, 'allocate'])->name('start.allocate');
        Route::get('material-invoices/spv', [\App\Http\Controllers\EFacturaInboxController::class, 'index'])->name('material-invoices.inbox');
        Route::post('material-invoices/spv/sincronizeaza', [\App\Http\Controllers\EFacturaInboxController::class, 'sync'])->name('material-invoices.inbox.sync');
        Route::post('material-invoices/spv/{message}/importa', [\App\Http\Controllers\EFacturaInboxController::class, 'import'])->name('material-invoices.inbox.import');
        Route::post('material-invoices/spv/{message}/ignora', [\App\Http\Controllers\EFacturaInboxController::class, 'ignore'])->name('material-invoices.inbox.ignore');
        Route::post('material-invoices/spv/{message}/restaureaza', [\App\Http\Controllers\EFacturaInboxController::class, 'restore'])->name('material-invoices.inbox.restore');
        Route::get('anaf/conectare', [\App\Http\Controllers\AnafConnectionController::class, 'connect'])->name('anaf.connect');
        Route::get('anaf/callback', [\App\Http\Controllers\AnafConnectionController::class, 'callback'])->name('anaf.callback');
        Route::delete('anaf/conectare', [\App\Http\Controllers\AnafConnectionController::class, 'disconnect'])->name('anaf.disconnect');
        Route::get('material-invoices/import', [\App\Http\Controllers\EFacturaImportController::class, 'create'])->name('material-invoices.import.create');
        Route::post('material-invoices/import/incarca', [\App\Http\Controllers\EFacturaImportController::class, 'upload'])->name('material-invoices.import.upload');
        Route::get('material-invoices/import/{token}', [\App\Http\Controllers\EFacturaImportController::class, 'show'])
            ->where('token', '[0-9a-f\-]{36}\.(xml|zip)')
            ->name('material-invoices.import.show');
        Route::post('material-invoices/import', [\App\Http\Controllers\EFacturaImportController::class, 'store'])->name('material-invoices.import.store');
        Route::get('material-invoices/{material_invoice}/original', [\App\Http\Controllers\EFacturaImportController::class, 'original'])->name('material-invoices.original');
        Route::resource('material-invoices', MaterialInvoiceController::class)->except('show');

        Route::middleware('plan:exports_csv')->group(function () {
            Route::get('exports', [ExportController::class, 'index'])->name('exports.index');
            Route::get('exports/preview', [ExportController::class, 'preview'])->name('exports.preview');
            Route::get('exports/projects', [ExportController::class, 'projectsCsv'])->name('exports.projects');
            Route::get('exports/quotes', [ExportController::class, 'quotesCsv'])->name('exports.quotes');
            Route::get('exports/materials', [ExportController::class, 'materialsCsv'])->name('exports.materials');
            Route::get('exports/costs', [ExportController::class, 'costsCsv'])->name('exports.costs');
            Route::get('exports/teams', [ExportController::class, 'teamsResponsibilitiesCsv'])->name('exports.teams');
            Route::get('exports/tasks', [ExportController::class, 'tasksCsv'])->name('exports.tasks');
            Route::get('exports/defects', [ExportController::class, 'defectsCsv'])->name('exports.defects');
            Route::get('exports/wbs', [ExportController::class, 'wbsCsv'])->name('exports.wbs');
            Route::get('exports/equipment', [ExportController::class, 'equipmentCsv'])->name('exports.equipment');
            Route::get('exports/documents', [ExportController::class, 'documentsCsv'])->name('exports.documents');
            Route::get('exports/stage-reports', [ExportController::class, 'stageReportsCsv'])->name('exports.stage-reports');
            Route::get('exports/stage-tasks', [ExportController::class, 'stageTasksCsv'])->name('exports.stage-tasks');
            Route::get('exports/stage-progress', [ExportController::class, 'stageProgressCsv'])->name('exports.stage-progress');
            Route::post('exports/saved-filters', [ExportController::class, 'storeSavedFilter'])->name('exports.saved-filters.store');
            Route::delete('exports/saved-filters/{savedExportFilter}', [ExportController::class, 'destroySavedFilter'])->name('exports.saved-filters.destroy');
            Route::post('exports/favorites', [ExportController::class, 'storeFavorite'])->name('exports.favorites.store');
            Route::delete('exports/favorites/{reportFavorite}', [ExportController::class, 'destroyFavorite'])->name('exports.favorites.destroy');
        });

        Route::middleware('plan:exports_enterprise')->group(function () {
            Route::get('exports/project/{project}/package', [ExportController::class, 'projectPackage'])->name('exports.project.package');
            Route::get('exports/workbook', [ExportController::class, 'workbook'])->name('exports.workbook');
            Route::get('exports/managerial-pdf', [ExportController::class, 'managerialPdf'])->name('exports.managerial-pdf');
            Route::post('exports/subscriptions', [ExportController::class, 'subscribe'])->name('exports.subscriptions.store');
            Route::post('exports/subscriptions/{subscription}/run', [ExportController::class, 'runSubscription'])->name('exports.subscriptions.run');
            Route::patch('exports/subscriptions/{subscription}/toggle', [ExportController::class, 'toggleSubscription'])->name('exports.subscriptions.toggle');
        });

        Route::patch('tasks/{task}/status', [TaskController::class, 'updateStatus'])->name('tasks.status');
        Route::patch('defects/{defect}/status', [DefectController::class, 'updateStatus'])->name('defects.status');
        Route::patch('quality-checks/{quality_check}/status', [QualityCheckController::class, 'updateStatus'])->name('quality-checks.status');
        Route::post('teams/{team}/members', [TeamController::class, 'storeMember'])->name('teams.members.store');
        Route::delete('teams/{team}/members/{member}', [TeamController::class, 'removeMember'])->name('teams.members.destroy');

        // Etape proiect (nested sub projects)
        Route::post('projects/{project}/phases', [ProjectPhaseController::class, 'store'])->name('phases.store');
        Route::put('projects/{project}/phases/{phase}', [ProjectPhaseController::class, 'update'])->name('phases.update');
        Route::patch('projects/{project}/phases/{phase}/timeline', [ProjectPhaseController::class, 'updateTimeline'])->name('phases.timeline.update');
        Route::delete('projects/{project}/phases/{phase}', [ProjectPhaseController::class, 'destroy'])->name('phases.destroy');
        Route::patch('projects/{project}/phases/{phase}/progress', [ProjectPhaseController::class, 'updateProgress'])->name('phases.progress');
        Route::post('projects/{project}/phases/{phase}/assignments', [PhaseTeamAssignmentController::class, 'store'])->name('phase-assignments.store');
        Route::delete('projects/{project}/phases/{phase}/assignments/{assignment}', [PhaseTeamAssignmentController::class, 'destroy'])->name('phase-assignments.destroy');
        Route::post('projects/{project}/phases/{phase}/equipment', [StageEquipmentController::class, 'store'])->name('stage-equipment.store');
        Route::delete('projects/{project}/phases/{phase}/equipment/{reservation}', [StageEquipmentController::class, 'destroy'])->name('stage-equipment.destroy');

        // Organizare santier
        Route::get('projects/{project}/organizare', [SiteOrganizationController::class, 'index'])->name('site-organization.index');
        Route::post('projects/{project}/organizare/staff-plans', [SiteOrganizationController::class, 'storeStaffPlan'])->name('site-organization.staff-plans.store');
        Route::patch('projects/{project}/organizare/staff-plans/{staffPlan}', [SiteOrganizationController::class, 'updateStaffPlan'])->name('site-organization.staff-plans.update');
        Route::delete('projects/{project}/organizare/staff-plans/{staffPlan}', [SiteOrganizationController::class, 'destroyStaffPlan'])->name('site-organization.staff-plans.destroy');
        Route::post('projects/{project}/organizare/staff-plans/{staffPlan}/time-entries', [SiteOrganizationController::class, 'storeTimeEntry'])->name('site-organization.staff-plans.time-entries.store');
        Route::delete('projects/{project}/organizare/staff-plans/{staffPlan}/time-entries/{timeEntry}', [SiteOrganizationController::class, 'destroyTimeEntry'])->name('site-organization.staff-plans.time-entries.destroy');
        Route::post('projects/{project}/organizare/contractor-plans', [SiteOrganizationController::class, 'storeContractorPlan'])->name('site-organization.contractor-plans.store');
        Route::patch('projects/{project}/organizare/contractor-plans/{contractorPlan}', [SiteOrganizationController::class, 'updateContractorPlan'])->name('site-organization.contractor-plans.update');
        Route::delete('projects/{project}/organizare/contractor-plans/{contractorPlan}', [SiteOrganizationController::class, 'destroyContractorPlan'])->name('site-organization.contractor-plans.destroy');
        Route::post('projects/{project}/organizare/material-plans', [SiteOrganizationController::class, 'storeMaterialPlan'])->name('site-organization.material-plans.store');
        Route::patch('projects/{project}/organizare/material-plans/{materialPlan}', [SiteOrganizationController::class, 'updateMaterialPlan'])->name('site-organization.material-plans.update');
        Route::delete('projects/{project}/organizare/material-plans/{materialPlan}', [SiteOrganizationController::class, 'destroyMaterialPlan'])->name('site-organization.material-plans.destroy');
        Route::post('projects/{project}/organizare/material-plans/apply-recipe', [SiteOrganizationController::class, 'applyMaterialRecipe'])->name('site-organization.material-plans.apply-recipe');
        Route::post('projects/{project}/organizare/equipment-plans', [SiteOrganizationController::class, 'storeEquipmentPlan'])->name('site-organization.equipment-plans.store');
        Route::patch('projects/{project}/organizare/equipment-plans/{equipmentPlan}', [SiteOrganizationController::class, 'updateEquipmentPlan'])->name('site-organization.equipment-plans.update');
        Route::delete('projects/{project}/organizare/equipment-plans/{equipmentPlan}', [SiteOrganizationController::class, 'destroyEquipmentPlan'])->name('site-organization.equipment-plans.destroy');
        Route::post('projects/{project}/organizare/logistics-plans', [SiteOrganizationController::class, 'storeLogisticsPlan'])->name('site-organization.logistics-plans.store');
        Route::patch('projects/{project}/organizare/logistics-plans/{logisticsPlan}', [SiteOrganizationController::class, 'updateLogisticsPlan'])->name('site-organization.logistics-plans.update');
        Route::delete('projects/{project}/organizare/logistics-plans/{logisticsPlan}', [SiteOrganizationController::class, 'destroyLogisticsPlan'])->name('site-organization.logistics-plans.destroy');
        Route::post('projects/{project}/organizare/compliance-plans', [SiteOrganizationController::class, 'storeCompliancePlan'])->name('site-organization.compliance-plans.store');
        Route::patch('projects/{project}/organizare/compliance-plans/{compliancePlan}', [SiteOrganizationController::class, 'updateCompliancePlan'])->name('site-organization.compliance-plans.update');
        Route::delete('projects/{project}/organizare/compliance-plans/{compliancePlan}', [SiteOrganizationController::class, 'destroyCompliancePlan'])->name('site-organization.compliance-plans.destroy');
        Route::post('projects/{project}/organizare/budget-plans', [SiteOrganizationController::class, 'storeBudgetPlan'])->name('site-organization.budget-plans.store');
        Route::patch('projects/{project}/organizare/budget-plans/{budgetPlan}', [SiteOrganizationController::class, 'updateBudgetPlan'])->name('site-organization.budget-plans.update');
        Route::delete('projects/{project}/organizare/budget-plans/{budgetPlan}', [SiteOrganizationController::class, 'destroyBudgetPlan'])->name('site-organization.budget-plans.destroy');
        Route::get('projects/{project}/organizare/export/pdf', [SiteOrganizationController::class, 'exportPdf'])->name('site-organization.export.pdf');
        Route::get('projects/{project}/organizare/export/xlsx', [SiteOrganizationController::class, 'exportXlsx'])->name('site-organization.export.xlsx');
        Route::post('projects/{project}/organizare/approve', [SiteOrganizationController::class, 'approvePlan'])->name('site-organization.approve');
        Route::post('projects/{project}/organizare/unapprove', [SiteOrganizationController::class, 'unapprovePlan'])->name('site-organization.unapprove');
        Route::get('projects/{project}/memento', [DailyBriefingController::class, 'show'])->name('daily-briefing.show');
        Route::patch('projects/{project}/memento/setari', [DailyBriefingController::class, 'updateSettings'])->name('daily-briefing.settings.update');
        Route::get('projects/{project}/memento/pdf', [DailyBriefingController::class, 'pdf'])->name('daily-briefing.pdf');
        Route::post('projects/{project}/roles', [ProjectController::class, 'storeRole'])->name('projects.roles.store');
        Route::post('projects/{project}/roles/bulk', [ProjectController::class, 'storeRolesBulk'])->name('projects.roles.bulk.store');
        Route::patch('projects/{project}/roles/{assignment}', [ProjectController::class, 'updateRole'])->name('projects.roles.update');
        Route::delete('projects/{project}/roles/{assignment}', [ProjectController::class, 'destroyRole'])->name('projects.roles.destroy');
        Route::post('projects/{project}/ai/invoice/extract', [ProjectAiToolsController::class, 'extractInvoice'])->name('projects.ai.invoice.extract');
        Route::post('projects/{project}/ai/invoice/commit', [ProjectAiToolsController::class, 'commitInvoice'])->name('projects.ai.invoice.commit');
        Route::post('projects/{project}/ai/budget-alert', [ProjectAiToolsController::class, 'budgetAlert'])->name('projects.ai.budget-alert');
        Route::post('projects/{project}/ai/estimate/generate', [ProjectAiToolsController::class, 'generateEstimate'])->name('projects.ai.estimate.generate');
        Route::post('projects/{project}/ai/estimate/commit', [ProjectAiToolsController::class, 'commitEstimate'])->name('projects.ai.estimate.commit');
    });
});

require __DIR__.'/auth.php';
