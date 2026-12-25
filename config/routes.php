<?php
use App\Router;

$router = new Router();



// CORE RECIPE ENDPOINTS 
$router->add('GET', '/recipes', 'RecipeController', 'getAllRecipes');
$router->add('POST', '/recipes', 'RecipeController', 'createRecipe'); 
$router->add('GET', '/recipes/single', 'RecipeController', 'getRecipeById');
$router->add('GET', '/recipes/variant-og-image', 'RecipeController', 'getVariantOgImage');
$router->add('GET', '/recipes/lineage', 'RecipeController', 'getRecipeLineage');

// AUTHENTICATION & USERS
$router->add('POST', '/login', 'AuthController', 'login');
$router->add('POST', '/auth/google', 'AuthController', 'googleAuth');
$router->add('POST', '/register', 'AuthController', 'register');
$router->add('POST', '/verify-email', 'AuthController', 'verifyEmail');
$router->add('POST', '/resend-verification', 'AuthController', 'resendVerification');
$router->add('POST', '/logout', 'AuthController', 'logout');
$router->add('POST', '/users/deduct-token', 'AuthController', 'deductToken');
$router->add('GET', '/admin/invites', 'AdminController', 'getInviteCodes');
$router->add('POST', '/admin/invites', 'AdminController', 'generateInviteCode');
$router->add('PUT', '/admin/invites/toggle', 'AdminController', 'toggleInviteCode');
$router->add('GET', '/admin/recipes', 'AdminController', 'getAdminRecipes');
$router->add('PUT', '/admin/recipes', 'AdminController', 'updateAdminRecipes');
$router->add('POST', '/admin/recipes/optimize-image', 'AdminController', 'optimizeRecipeImage');
$router->add('POST', '/admin/avatars/optimize', 'AdminController', 'optimizeUserAvatars');
$router->add('GET', '/admin/emma-context', 'AdminController', 'getAdminEmmaContext');
$router->add('PUT', '/admin/emma-context', 'AdminController', 'saveAdminEmmaContext');
$router->add('DELETE', '/admin/emma-context', 'AdminController', 'deleteAdminEmmaContext');
$router->add('GET', '/admin/usage', 'AdminController', 'getUsageAnalytics');
$router->add('GET', '/admin/settings/signup-tokens', 'AdminController', 'getSignupTokenSetting');
$router->add('PUT', '/admin/settings/signup-tokens', 'AdminController', 'saveSignupTokenSetting');
$router->add('GET', '/admin/settings/ai-limits', 'AdminController', 'getAiLimitsSetting');
$router->add('PUT', '/admin/settings/ai-limits', 'AdminController', 'saveAiLimitsSetting');
$router->add('POST', '/admin/users/gift-premium', 'AdminController', 'giftUserPremium');
$router->add('GET', '/admin/security-alerts', 'AdminController', 'getSecurityAlerts');
$router->add('POST', '/admin/security-alerts/action', 'AdminController', 'handleSecurityAlertAction');
$router->add('GET', '/admin/settings/tier-privileges', 'AdminController', 'getTierPrivilegesSetting');
$router->add('PUT', '/admin/settings/tier-privileges', 'AdminController', 'saveTierPrivilegesSetting');
$router->add('POST', '/admin/users/grant-tokens', 'AdminController', 'grantUserTokens');
$router->add('PUT', '/admin/users/suspend', 'AdminController', 'toggleUserSuspension');
$router->add('DELETE', '/admin/users', 'AdminController', 'deleteUserAccount');
$router->add('POST', '/users/request-reset', 'AuthController', 'requestPasswordReset');
$router->add('POST', '/users/reset-password', 'AuthController', 'resetPassword');

// RECIPE MANAGEMENT
$router->add('PUT', '/recipes', 'RecipeController', 'updateRecipe');
$router->add('PUT', '/recipes/draft', 'RecipeController', 'toggleDraft');
$router->add('DELETE', '/recipes', 'RecipeController', 'deleteRecipe');
$router->add('POST', '/recipes/rate', 'RecipeController', 'rateRecipe');

// COMMENTS & ENGAGEMENT
$router->add('GET', '/recipes/comments', 'RecipeController', 'getRecipeComments');
$router->add('POST', '/recipes/comments', 'RecipeController', 'addRecipeComment');
$router->add('PUT', '/recipes/comments', 'RecipeController', 'updateRecipeComment');
$router->add('DELETE', '/recipes/comments', 'RecipeController', 'deleteRecipeComment');
$router->add('POST', '/recipes/comments/vote', 'RecipeController', 'voteOnComment');

// FAVORITES & USER RECIPES
$router->add('POST', '/recipes/favorite', 'RecipeController', 'toggleFavorite');
$router->add('GET', '/recipes/favorites', 'RecipeController', 'getUserFavorites');
$router->add('POST', '/recipes/attach-photo', 'RecipeController', 'publishWithPhoto');
$router->add('POST', '/recipes/photos', 'RecipeController', 'addRecipePhotos');
$router->add('PUT', '/recipes/primary-photo', 'RecipeController', 'setPrimaryPhoto');
$router->add('DELETE', '/recipes/photos', 'RecipeController', 'deleteRecipePhoto');
$router->add('PUT', '/recipes/title', 'RecipeController', 'updateRecipeTitle');
$router->add('POST', '/recipes/calculate-nutrition', 'RecipeController', 'calculateNutrition');
$router->add('POST', '/recipes/create-variant', 'RecipeController', 'createRecipeVariant');
$router->add('POST', '/recipes/upgrade-nutrition', 'RecipeController', 'upgradeRecipeNutrition');
$router->add('POST', '/recipes/publish-draft', 'RecipeController', 'publishDraft');

// USER PROFILES & FOLLOWING
$router->add('GET', '/users/profile', 'ProfileController', 'getProfile');
$router->add('GET', '/users/profile-og-image', 'ProfileController', 'getProfileOgImage');
$router->add('PUT', '/users/profile', 'ProfileController', 'updateProfile');
$router->add('PUT', '/users/wellness', 'ProfileController', 'updateWellness');
$router->add('PUT', '/users/email', 'ProfileController', 'updateEmail');
$router->add('PUT', '/users/password', 'ProfileController', 'updatePassword');
$router->add('DELETE', '/users/me', 'ProfileController', 'deleteOwnAccount');
$router->add('POST', '/users/follow', 'ProfileController', 'toggleFollow');
$router->add('GET', '/users/following', 'ProfileController', 'getFollowing');

// EXTRAS & MEDIA
$router->add('POST', '/upload', 'RecipeController', 'uploadImages');
$router->add('POST', '/recipes/save-generated', 'RecipeController', 'saveGeneratedRecipe');

// AI PROXY (KEEPS GEMINI API KEY SERVER-SIDE)
$router->add('POST', '/ai/chat', 'AiController', 'chat');
$router->add('POST', '/ai/image', 'AiController', 'generateImage');
$router->add('POST', '/ai/live-token', 'AiController', 'createLiveToken');
$router->add('POST', '/ai/live-minute', 'AiController', 'logMealPlannerLiveMinute');
$router->add('POST', '/ai/google-drive-fetch', 'AiController', 'fetchGoogleDriveFile');
$router->add('POST', '/ai/recipe-tts', 'AiController', 'getOrGenerateRecipeTts');
$router->add('POST', '/ai/tts', 'AiController', 'generateTts');

// PAYMENTS & TOKEN PURCHASES
$router->add('GET', '/payments/config', 'PaymentController', 'getPaymentConfig');
$router->add('POST', '/payments/create-checkout-session', 'PaymentController', 'createCheckoutSession');
$router->add('POST', '/payments/create-membership-checkout', 'PaymentController', 'createMembershipCheckoutSession');
$router->add('POST', '/payments/create-portal-session', 'PaymentController', 'createPortalSession');
$router->add('POST', '/payments/verify-session', 'PaymentController', 'verifyCheckoutSession');
$router->add('POST', '/payments/webhook', 'PaymentController', 'handleWebhook');

// MEAL PLANNER
$router->add('GET', '/meal-plans', 'MealPlanController', 'getMealPlans');
$router->add('GET', '/meal-plans/recipes', 'MealPlanController', 'getPlannableRecipes');
$router->add('POST', '/meal-plans', 'MealPlanController', 'addMealPlanEntry');
$router->add('PUT', '/meal-plans', 'MealPlanController', 'updateMealPlanEntry');
$router->add('DELETE', '/meal-plans', 'MealPlanController', 'deleteMealPlanEntry');
$router->add('GET', '/meal-plans/usda-search', 'MealPlanController', 'searchUsdaFoods');
$router->add('POST', '/meal-plans/copy-range', 'MealPlanController', 'copyMealPlanRange');
$router->add('POST', '/meal-plans/share', 'MealPlanController', 'createSharedMealPlan');
$router->add('GET', '/meal-plans/share', 'MealPlanController', 'getSharedMealPlan');
$router->add('POST', '/meal-plans/import-share', 'MealPlanController', 'importSharedMealPlan');

// RECENT CHATS (30-DAY DATABASE STORAGE)
$router->add('GET', '/chats', 'ChatController', 'getRecentChats');
$router->add('POST', '/chats', 'ChatController', 'saveChatSession');
$router->add('DELETE', '/chats', 'ChatController', 'deleteChatSession');

// NOTIFICATIONS
$router->add('GET', '/notifications', 'NotificationController', 'getNotifications');
$router->add('PUT', '/notifications/read', 'NotificationController', 'markRead');
$router->add('DELETE', '/notifications', 'NotificationController', 'deleteNotification');
$router->add('GET', '/notifications/push-key', 'NotificationController', 'getPushKey');
$router->add('POST', '/notifications/push-subscribe', 'NotificationController', 'subscribePush');
$router->add('POST', '/notifications/push-unsubscribe', 'NotificationController', 'unsubscribePush');
$router->add('POST', '/notifications/push-test', 'NotificationController', 'sendTestPush');

// FITNESS ACTIVITIES & ACHIEVEMENTS
$router->add('GET', '/fitness-activities', 'FitnessController', 'getActivities');
$router->add('POST', '/fitness-activities', 'FitnessController', 'addActivity');
$router->add('DELETE', '/fitness-activities', 'FitnessController', 'deleteActivity');
$router->add('GET', '/achievements', 'AchievementController', 'getMyAchievements');

// RECIPE STORIES (USER BLOG POSTS & SOCIAL SHARING)
$router->add('GET', '/admin/stories', 'StoryController', 'getAdminStories');
$router->add('GET', '/stories', 'StoryController', 'getStories');
$router->add('GET', '/stories/single', 'StoryController', 'getStoryBySlug');
$router->add('GET', '/stories/og-image', 'StoryController', 'getStoryOgImage');
$router->add('POST', '/stories', 'StoryController', 'createStory');
$router->add('PUT', '/stories', 'StoryController', 'updateStory');
$router->add('DELETE', '/stories', 'StoryController', 'deleteStory');
$router->add('POST', '/stories/upload-image', 'StoryController', 'uploadStoryImage');
$router->add('POST', '/stories/like', 'StoryController', 'toggleStoryLike');
$router->add('GET', '/stories/comments', 'StoryController', 'getStoryComments');
$router->add('POST', '/stories/comments', 'StoryController', 'addStoryComment');
$router->add('PUT', '/stories/comments', 'StoryController', 'updateStoryComment');
$router->add('DELETE', '/stories/comments', 'StoryController', 'deleteStoryComment');
$router->add('POST', '/stories/comments/vote', 'StoryController', 'voteOnStoryComment');

// CONTACT FORM (DIRECT EMAIL, NO DATABASE STORAGE)
$router->add('POST', '/contact', 'ContactController', 'submit');

// BETA FEEDBACK TRACKER
$router->add('GET', '/beta-feedback/status', 'BetaFeedbackController', 'getStatus');
$router->add('POST', '/beta-feedback', 'BetaFeedbackController', 'submit');
$router->add('GET', '/admin/beta-feedback', 'BetaFeedbackController', 'getAdminList');
$router->add('POST', '/admin/beta-feedback/toggle', 'BetaFeedbackController', 'toggleVisibility');
$router->add('PUT', '/admin/beta-feedback', 'BetaFeedbackController', 'updateItem');
$router->add('DELETE', '/admin/beta-feedback', 'BetaFeedbackController', 'deleteItem');

return $router;