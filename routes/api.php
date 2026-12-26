<?php

use App\Http\Middleware\SubscriptionQuota;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\AgenceController;
use App\Http\Controllers\API\UserController;
use App\Http\Controllers\API\ChauffeurController;
use App\Http\Controllers\API\TicketSupportController;
use App\Http\Controllers\API\SalaireChauffeurController;
use App\Http\Controllers\API\VehiculeController;
use App\Http\Controllers\API\CourseControlleur;
use App\Http\Controllers\API\ColisController;
use App\Http\Controllers\API\ItineraryController;
use App\Http\Controllers\API\PassagerController;
use App\Models\User;
use App\Http\Controllers\API\TravellerController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

// =============================================
// ROUTES D'AUTHENTIFICATION
// =============================================

Route::get('/test', function () {
    return response()->json([
        'message' => 'API MOTOKA fonctionne',
        'status' => 'success'
    ]);
});

Route::get('/annuaire', [\App\Http\Controllers\API\AgencyDirectoryController::class,'index'])->middleware('throttle:60,1');
Route::get('/annuaire/{id}', [\App\Http\Controllers\API\AgencyDirectoryController::class,'show'])->whereNumber('id')->middleware('throttle:60,1');
Route::get('/voyages', \App\Http\Controllers\API\PublicTripController::class)->middleware('throttle:60,1');
Route::prefix('voyageur')->controller(TravellerController::class)->group(function () {
    Route::post('/inscription', 'register')->middleware('throttle:6,10,traveller-register');
    Route::post('/connexion', 'login')->middleware('throttle:10,1,traveller-login');
    Route::middleware(['auth:sanctum','throttle:90,1,traveller-api'])->group(function () {
        Route::get('/favoris', [\App\Http\Controllers\API\AgencyDirectoryController::class,'favorites']);
        Route::put('/favoris/{id}', [\App\Http\Controllers\API\AgencyDirectoryController::class,'favorite'])->whereNumber('id');
        Route::get('/profil', 'profile');
        Route::put('/profil', 'update');
        Route::put('/mot-de-passe', 'password')->middleware('throttle:5,10,traveller-password');
        Route::post('/deconnexion', 'logout');
        Route::get('/voyages/{id}/sieges', 'seatMap');
        Route::get('/fidelite/alertes', [\App\Http\Controllers\API\LoyaltyController::class,'alerts']);
        Route::patch('/fidelite/alertes', [\App\Http\Controllers\API\LoyaltyController::class,'updateAlerts']);
        Route::get('/fidelite', [\App\Http\Controllers\API\LoyaltyController::class,'wallet']);
        Route::get('/nouveautes', [\App\Http\Controllers\API\AgencyDirectoryController::class,'departures']);
        Route::get('/historique', [\App\Http\Controllers\API\AgencyDirectoryController::class,'history']);
        Route::post('/historique/{id}/avis', [\App\Http\Controllers\API\AgencyDirectoryController::class,'review'])->whereNumber('id');
        Route::get('/reservations', 'index');
        Route::get('/reservations/{id}/recompenses','reward')->whereNumber('id');
        Route::post('/reservations/{id}/recompenses','reward')->whereNumber('id');
        Route::get('/reservations/{id}/billets/{person}', 'ticket')->middleware('throttle:20,1,traveller-pdf');
        Route::post('/reservations', 'store')->middleware('throttle:10,1,traveller-hold');
        Route::delete('/reservations/{id}', 'cancel');
    });
});

Route::post('/public/verification', \App\Http\Controllers\API\PublicVerificationController::class)
    ->middleware('throttle:20,1,public-verification');

Route::prefix('mot-de-passe')->controller(\App\Http\Controllers\API\RecoveryController::class)->group(function () {
    Route::post('/code', 'send')->middleware('throttle:6,10,recovery-request');
    Route::post('/reinitialiser', 'reset')->middleware('throttle:12,10,recovery-confirm');
});

Route::post('/login', [AuthController::class, 'login']);
Route::post('/register-agence/code', [AgenceController::class, 'registrationCode'])->middleware('throttle:6,10');
Route::post('/register-agence', [AgenceController::class, 'registerFull'])->middleware('throttle:12,10');

// =============================================
// ROUTES PROTÉGÉES
// =============================================

Route::middleware(['auth:sanctum', \App\Http\Middleware\ActiveAccount::class])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    
    // Informations sur l'agence actuelle
    Route::get('/agence', [AgenceController::class, 'getCurrentAgency']);
    Route::put('/agence/settings', [AgenceController::class, 'updateSettings']);

    // Gestion des agences (super_admin uniquement)
    Route::apiResource('agences', AgenceController::class);
    Route::apiResource('abonnements', \App\Http\Controllers\API\AbonnementController::class)->only(['index', 'show', 'update']);
    Route::get('/agences/{id}/abonnement', [\App\Http\Controllers\API\AbonnementController::class, 'summary']);
    Route::post('/agences/{id}/renouveler', [\App\Http\Controllers\API\AbonnementController::class, 'renew']);
    
    // Gestion des succursales
    Route::get('/succursales/responsables', [\App\Http\Controllers\API\SuccursaleController::class, 'managers']);
    Route::apiResource('succursales', \App\Http\Controllers\API\SuccursaleController::class)->middlewareFor('store', SubscriptionQuota::class.':succursales');
    
    // Gestion des utilisateurs (admin_agence, dispatcher)
    Route::get('/admin/users', [UserController::class, 'index']);
    Route::get('/admin/users/{id}', [UserController::class, 'show']);
    Route::post('/admin/users/admin-agence', [UserController::class, 'storeAdminAgence'])->middleware(SubscriptionQuota::class.':utilisateurs');
    Route::post('/admin/users/dispatcher', [UserController::class, 'storeDispatcher'])->middleware(SubscriptionQuota::class.':utilisateurs');
    Route::post('/admin/users/admin-succursale', [UserController::class, 'storeAdminSuccursale'])->middleware(SubscriptionQuota::class.':utilisateurs');
    Route::put('/admin/users/{id}', [UserController::class, 'update']);
    Route::delete('/admin/users/{id}', [UserController::class, 'destroy']);
    
    // 🔁 Activer/Désactiver un compte utilisateur
    Route::put('/admin/users/{id}/toggle-status', [UserController::class, 'toggleStatus']);
    Route::put('/user/change-password', [UserController::class, 'changePassword']);
    
    // =============================================
    // GESTION DES AGENCES (SuperAdmin)
    // =============================================
    Route::put('/agences/{id}/toggle-status', [AgenceController::class, 'toggleStatus']);
    Route::put('/agences/{id}/update-plan', [AgenceController::class, 'updatePlan']);
    
    // =============================================
    // GESTION DES CHAUFFEURS
    // =============================================
    
    // Routes accessibles par l'admin (création du compte chauffeur)
    Route::get('/admin/chauffeurs', [ChauffeurController::class, 'index']);
    Route::post('/admin/chauffeurs', [ChauffeurController::class, 'store'])->middleware(SubscriptionQuota::class.':utilisateurs');
    Route::get('/admin/chauffeurs/{id}/performance', [ChauffeurController::class, 'performance']);
    Route::post('/admin/chauffeurs/{id}/courses/{course}/evaluation', [ChauffeurController::class, 'evaluate']);
    Route::get('/admin/chauffeurs/{id}/courses', [ChauffeurController::class, 'courses']);
    Route::get('/admin/chauffeurs/{id}/salaires', [SalaireChauffeurController::class, 'index']);
    Route::post('/admin/chauffeurs/{id}/salaires', [SalaireChauffeurController::class, 'prepare']);
    Route::post('/admin/chauffeurs/{id}/salaires/{salary}/payer', [SalaireChauffeurController::class, 'pay']);
    Route::get('/chauffeur/salaires', [SalaireChauffeurController::class, 'mine']);
    Route::get('/admin/chauffeurs/{id}', [ChauffeurController::class, 'show']);
    Route::put('/admin/chauffeurs/{id}', [ChauffeurController::class, 'updateByAdmin']);
    Route::delete('/admin/chauffeurs/{id}', [ChauffeurController::class, 'destroy']);
    
    // Routes accessibles par le chauffeur (profil)
    Route::get('/chauffeur/profile', [ChauffeurController::class, 'getMyProfile']);
    Route::post('/chauffeur/complete-profile', [ChauffeurController::class, 'completeProfile']);
    Route::put('/chauffeur/profile', [ChauffeurController::class, 'updateMyProfile']);
    
    // =============================================
    // GESTION DES VÉHICULES
    // =============================================
    
    // Voir les véhicules par statut
    Route::post('/vehicules/{vehicule}/maintenances', [VehiculeController::class, 'recordMaintenance']);
    Route::get('/vehicules/{vehicule}/maintenances', [VehiculeController::class, 'maintenances']);
    Route::get('/vehicules/{vehicule}/alertes', [VehiculeController::class, 'alertes']);
    Route::get('/vehicules/disponibles', [VehiculeController::class, 'getDisponibles']);
    Route::get('/vehicules/en-mission', [VehiculeController::class, 'getEnMission']);
    Route::get('/vehicules/maintenance', [VehiculeController::class, 'getEnMaintenance']);
    
    // Actions sur les véhicules
    Route::put('/vehicules/{vehicule}/plan-sieges', [VehiculeController::class, 'seatPlan']);
    Route::put('/vehicules/{vehicule}/assigner', [VehiculeController::class, 'assignerCourse']);
    Route::put('/vehicules/{vehicule}/liberer', [VehiculeController::class, 'liberer']);
    Route::put('/vehicules/{vehicule}/maintenance', [VehiculeController::class, 'mettreMaintenance']);
    Route::put('/vehicules/{vehicule}/remettre-service', [VehiculeController::class, 'remettreEnService']);
    Route::put('/vehicules/{vehicule}/kilometrage', [VehiculeController::class, 'updateKilometrage']);
    
    Route::get('/chauffeurs/disponibles', [ChauffeurController::class, 'available']);
    // Actions sur les courses
    Route::post('/courses/{id}/colis', [CourseControlleur::class, 'attacherColis']);

    // CRUD standard
    Route::apiResource('vehicules', VehiculeController::class)->middlewareFor('store', SubscriptionQuota::class.':vehicules');
    Route::get('/flotte', [\App\Http\Controllers\API\PositionController::class, 'fleet']);
    Route::get('/courses/{id}/positions', [\App\Http\Controllers\API\PositionController::class, 'index']);
    Route::post('/courses/{id}/positions', [\App\Http\Controllers\API\PositionController::class, 'store']);
    Route::post('/courses/{id}/signaler', [CourseControlleur::class, 'signal']);
    Route::get('/courses/succursales', [CourseControlleur::class, 'branches']);
    Route::post('/courses/clients', [CourseControlleur::class, 'createClient']);
    Route::prefix('notifications')->controller(\App\Http\Controllers\API\NotificationController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('/compteur', 'count');
        Route::get('/push', 'settings');
        Route::put('/push', 'preferences');
        Route::put('/push/appareil', 'registerDevice')->middleware('throttle:30,1');
        Route::delete('/push/appareil', 'removeDevice');
        Route::get('/{id}', 'show')->whereNumber('id');
        Route::post('/marquer-lue/{id}', 'read');
        Route::post('/lire-selection', 'readSelection');
        Route::post('/tout-lire', 'readAll');
    });

    Route::prefix('support')->controller(TicketSupportController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/{id}', 'show');
        Route::post('/{id}/messages', 'reply');
        Route::patch('/{id}', 'update');
    });

    Route::get('/courses/clients', [CourseControlleur::class, 'clients']);
    Route::apiResource('courses', CourseControlleur::class);
    Route::post('/colis/{id}/reprise', [ColisController::class, 'openingBalance']);
    Route::get('/colis/{id}/reglements', [ColisController::class, 'payments']);
    Route::post('/colis/{id}/reglements', [ColisController::class, 'pay'])->middleware('throttle:30,1,parcel-payment');
    Route::get('/colis/{id}/courses', [ColisController::class, 'trips']);
    Route::post('/colis/{id}/code', [ColisController::class, 'renew']);
    Route::apiResource('colis', ColisController::class);
    Route::apiResource('itineraries', ItineraryController::class);
    Route::post('/courses/{id}/embarquement', [PassagerController::class, 'board']);
    Route::get('/passagers/{id}/reglements', [PassagerController::class, 'payments']);
    Route::post('/passagers/{id}/reglements', [PassagerController::class, 'pay']);
    Route::post('/passagers/{id}/billet', [PassagerController::class, 'issue']);
    Route::apiResource('passagers', PassagerController::class);
    Route::get('/dashboard/statistiques', [\App\Http\Controllers\API\DashboardController::class, 'index']);
    Route::get('/agences/{id}/documents', [\App\Http\Controllers\API\CommercialDocumentController::class, 'index'])->whereNumber('id');
    Route::post('/agences/{id}/documents', [\App\Http\Controllers\API\CommercialDocumentController::class, 'save'])->whereNumber('id');
    Route::post('/agences/{id}/documents/apercu', [\App\Http\Controllers\API\CommercialDocumentController::class, 'preview'])->whereNumber('id');
    Route::get('/agences/{id}/conditions', [\App\Http\Controllers\API\SalesRulesController::class, 'index'])->whereNumber('id');
    Route::post('/agences/{id}/conditions', [\App\Http\Controllers\API\SalesRulesController::class, 'save'])->whereNumber('id');
    Route::get('/agences/{id}/fidelite/statistiques', [\App\Http\Controllers\API\LoyaltyController::class,'stats'])->whereNumber('id');
    Route::get('/agences/{id}/fidelite/recompenses', [\App\Http\Controllers\API\LoyaltyController::class,'rewards'])->whereNumber('id');
    Route::post('/agences/{id}/fidelite/recompenses', [\App\Http\Controllers\API\LoyaltyController::class,'saveReward'])->whereNumber('id');
    Route::put('/agences/{id}/fidelite/recompenses/{reward}', [\App\Http\Controllers\API\LoyaltyController::class,'saveReward'])->whereNumber(['id','reward']);
    Route::get('/agences/{id}/fidelite', [\App\Http\Controllers\API\LoyaltyController::class,'show'])->whereNumber('id');
    Route::put('/agences/{id}/fidelite', [\App\Http\Controllers\API\LoyaltyController::class,'save'])->whereNumber('id');
    Route::get('/agences/{id}/avis', [\App\Http\Controllers\API\AgencyDirectoryController::class,'reviews'])->whereNumber('id');
    Route::get('/agences/{id}/identite', [\App\Http\Controllers\API\DocumentController::class, 'identity'])->whereNumber('id');
    Route::post('/agences/{id}/identite', [\App\Http\Controllers\API\DocumentController::class, 'saveIdentity'])->whereNumber('id');
    Route::post('/documents/logo/{id}', [\App\Http\Controllers\API\DocumentController::class, 'logo'])->whereNumber('id');
    Route::get('/documents/{type}/{id?}', [\App\Http\Controllers\API\DocumentController::class, 'download'])->whereNumber('id');
    Route::get('/finances/echeances', [\App\Http\Controllers\API\CashController::class, 'dues']);
    Route::post('/finances/echeances', [\App\Http\Controllers\API\CashController::class, 'newDebt']);
    Route::post('/finances/echeances/{id}/payer', [\App\Http\Controllers\API\CashController::class, 'payDebt'])->whereNumber('id');
    Route::get('/finances/caisse/chauffeurs', [\App\Http\Controllers\API\CashController::class, 'driverAccounts']);
    Route::post('/finances/caisse/chauffeurs', [\App\Http\Controllers\API\CashController::class, 'payDriver']);
    Route::get('/finances/caisse/transferts', [\App\Http\Controllers\API\CashController::class, 'transfers']);
    Route::post('/finances/caisse/transferts', [\App\Http\Controllers\API\CashController::class, 'transfer']);
    Route::post('/finances/caisse/transferts/{id}', [\App\Http\Controllers\API\CashController::class, 'decide'])->whereNumber('id');
    Route::get('/finances/caisse', [\App\Http\Controllers\API\CashController::class, 'index']);
    Route::get('/finances/caisse/historique', [\App\Http\Controllers\API\CashController::class, 'history']);
    Route::post('/finances/caisse', [\App\Http\Controllers\API\CashController::class, 'change']);
    Route::get('/finances/affectations', [\App\Http\Controllers\API\ProfitController::class, 'options']);
    Route::get('/finances/controle', [\App\Http\Controllers\API\ControlController::class, 'index']);
    Route::post('/finances/controle/plafonds', [\App\Http\Controllers\API\ControlController::class, 'limit']);
    Route::post('/finances/controle/{id}', [\App\Http\Controllers\API\ControlController::class, 'decide'])->whereNumber('id');
    Route::get('/finances/budgets', [\App\Http\Controllers\API\BudgetController::class, 'index']);
    Route::post('/finances/budgets', [\App\Http\Controllers\API\BudgetController::class, 'save']);
    Route::get('/finances/fidelite', [\App\Http\Controllers\API\ProfitController::class, 'loyalty']);
    Route::get('/finances/rentabilite', [\App\Http\Controllers\API\ProfitController::class, 'index']);
    Route::get('/finances/rapport', [\App\Http\Controllers\API\TransactionFinanceController::class, 'rapport']);
    foreach ([
        'transactions-finances' => \App\Http\Controllers\API\TransactionFinanceController::class,
        'depenses' => \App\Http\Controllers\API\DepenseController::class,
    ] as $path => $controller) {
        Route::apiResource($path, $controller)->only(['index', 'show', 'store']);
        Route::post("/$path/{id}/annuler", [$controller, 'annuler']);
    }
    
    // Dashboard (optionnel)
    Route::get('/dashboard', function () {
        return response()->json([
            'message' => 'Bienvenue sur le tableau de bord MOTOKA',
            'user' => Auth::user()
        ]);
    });
});