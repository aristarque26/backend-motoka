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
        Route::post('/marquer-lue/{id}', 'read');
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
    Route::post('/colis/{id}/code', [ColisController::class, 'renew']);
    Route::apiResource('colis', ColisController::class);
    Route::apiResource('itineraries', ItineraryController::class);
    Route::post('/courses/{id}/embarquement', [PassagerController::class, 'board']);
    Route::get('/passagers/{id}/reglements', [PassagerController::class, 'payments']);
    Route::post('/passagers/{id}/reglements', [PassagerController::class, 'pay']);
    Route::post('/passagers/{id}/billet', [PassagerController::class, 'issue']);
    Route::apiResource('passagers', PassagerController::class);
    Route::get('/dashboard/statistiques', [\App\Http\Controllers\API\DashboardController::class, 'index']);
    Route::post('/documents/logo/{id}', [\App\Http\Controllers\API\DocumentController::class, 'logo'])->whereNumber('id');
    Route::get('/documents/{type}/{id?}', [\App\Http\Controllers\API\DocumentController::class, 'download'])->whereNumber('id');
    Route::get('/finances/caisse', [\App\Http\Controllers\API\CashController::class, 'index']);
    Route::get('/finances/caisse/historique', [\App\Http\Controllers\API\CashController::class, 'history']);
    Route::post('/finances/caisse', [\App\Http\Controllers\API\CashController::class, 'change']);
    Route::get('/finances/affectations', [\App\Http\Controllers\API\ProfitController::class, 'options']);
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