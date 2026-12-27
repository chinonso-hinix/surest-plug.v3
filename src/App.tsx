/**
 * Surest Plug - Main React Application
 * Full-featured digital marketplace for Ready-Made Websites, Custom Development, and SMM Boosting.
 * Direct real Firebase Authentication + FollowSPanel SMM integration.
 * Deployable on InfinityFree (PHP 8.x + MySQL backend + Vite React SPA).
 */

import React, { useState, useEffect } from 'react';
import { store } from './lib/store';
import { 
  loginWithFirebase, 
  registerWithFirebase, 
  loginWithGoogle, 
  logoutFirebase, 
  onFirebaseAuthStateChanged 
} from './lib/firebase';
import { User, Product, Order, Transaction, Deposit, CustomOrder, SupportTicket, SystemSettings } from './types';
import { loginWithPHP, registerWithPHP, getPHPCurrentUser, getPHPUsers, logoutPHP } from './lib/phpAuth';

// Components
import { Header } from './components/Header';
import { AnnouncementTicker } from './components/AnnouncementTicker';
import { Footer } from './components/Footer';
import { SPLoader } from './components/SPLoader';
import { ErrorBoundary } from './components/ErrorBoundary';
import { ComingSoonModal } from './components/ComingSoonModal';
import { PurchaseCelebrationModal } from './components/PurchaseCelebrationModal';
import { PurchaseCelebrationToast } from './components/PurchaseCelebrationToast';
import { MilestoneCelebrationModal } from './components/MilestoneCelebrationModal';

// Pages
import { HomePage } from './pages/HomePage';
import { MarketplacePage } from './pages/MarketplacePage';
import { CustomWebsitePage } from './pages/CustomWebsitePage';
import { BoostingPage } from './pages/BoostingPage';
import { SocialMediaLogsPage } from './pages/SocialMediaLogsPage';
import { XclusiveToolsPage } from './pages/XclusiveToolsPage';
import { InternationalNumbersPage } from './pages/InternationalNumbersPage';
import { DashboardPage } from './pages/DashboardPage';
import { AdminDashboardPage } from './pages/AdminDashboardPage';
import { AuthPage } from './pages/AuthPages';
import { StaticPage } from './pages/StaticPages';
import { DeploymentZipPage } from './pages/DeploymentZipPage';

export const App: React.FC = () => {
  // Navigation & UI State
  const [currentRoute, setCurrentRoute] = useState<string>(() => {
    try {
      if (sessionStorage.getItem('sp_force_login_after_timeout') === '1') {
        sessionStorage.removeItem('sp_force_login_after_timeout');
        return 'login';
      }
    } catch {}
    return 'home';
  });
  const [dashboardTab, setDashboardTab] = useState<string>('dashboard');
  const [adminTab, setAdminTab] = useState<string>('overview');
  const [searchQuery, setSearchQuery] = useState<string>('');
  
  // Loading & Modal State
  const [isInitialLoading, setIsInitialLoading] = useState<boolean>(true);
  const [isLoading, setIsLoading] = useState<boolean>(false);
  const [loadingMessage, setLoadingMessage] = useState<string>('Loading digital marketplace & services...');
  const [comingSoonService, setComingSoonService] = useState<string | null>(null);

  // Startup splash screen controller: Enforces minimum 5s duration with 8s failsafe timeout
  useEffect(() => {
    const MIN_SPLASH_TIME = 5000; // 5 seconds minimum
    const MAX_SPLASH_TIME = 8000; // 8 seconds maximum failsafe

    const minTimer = setTimeout(() => {
      setIsInitialLoading(false);
    }, MIN_SPLASH_TIME);

    const failsafeTimer = setTimeout(() => {
      setIsInitialLoading(false);
    }, MAX_SPLASH_TIME);

    return () => {
      clearTimeout(minTimer);
      clearTimeout(failsafeTimer);
    };
  }, []);
  
  // Celebration State (Purchase & Referral Milestone)
  const [celebrationOrder, setCelebrationOrder] = useState<Order | null>(null);
  const [showCelebrationToast, setShowCelebrationToast] = useState<boolean>(false);
  const [showCelebrationModal, setShowCelebrationModal] = useState<boolean>(false);
  const [milestoneCelebration, setMilestoneCelebration] = useState<{ user: User; code: string } | null>(null);

  // Core Data State
  const [currentUser, setCurrentUser] = useState<User | null>(store.getCurrentUser());
  const [products, setProducts] = useState<Product[]>(store.getProducts());
  const [orders, setOrders] = useState<Order[]>([]);
  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [deposits, setDeposits] = useState<Deposit[]>([]);
  const [customOrders, setCustomOrders] = useState<CustomOrder[]>([]);
  const [supportTickets, setSupportTickets] = useState<SupportTicket[]>([]);
  const [settings, setSettings] = useState<SystemSettings>(store.getSettings());
  const [usersList, setUsersList] = useState<User[]>([]);

  // Refresh data whenever current user or route changes
  const refreshData = () => {
    const user = store.getCurrentUser();
    setCurrentUser(user);
    setProducts(store.getProducts());
    setSettings(store.getSettings());

    if (user) {
      if (user.role === 'admin') {
        setOrders(store.getOrders());
        setTransactions(store.getTransactions());
        setDeposits(store.getDeposits());
        setCustomOrders(store.getCustomOrders());
        setSupportTickets(store.getSupportTickets());
        setUsersList(store.getAllUsers());
      } else {
        setOrders(store.getUserOrders(user.id));
        setTransactions(store.getUserTransactions(user.id));
        setDeposits(store.getUserDeposits(user.id));
        setCustomOrders(store.getUserCustomOrders(user.id));
        setSupportTickets(store.getUserSupportTickets(user.id));
        setUsersList([]);
      }
    } else {
      setOrders([]);
      setTransactions([]);
      setDeposits([]);
      setCustomOrders([]);
      setSupportTickets([]);
      setUsersList([]);
    }
  };

  const refreshSupportTicketsFromServer = async () => {
    try {
      const response = await fetch('/api/support.php', { cache: 'no-store', credentials: 'same-origin' });
      const result = await response.json();
      if (!response.ok || result.success !== true || !Array.isArray(result.tickets)) {
        throw new Error(result.error || 'Unable to load support tickets.');
      }
      store.syncServerSupportTickets(result.tickets as SupportTicket[]);
      setSupportTickets(store.getSupportTickets());
      return true;
    } catch (error) {
      console.warn('[Support] MySQL ticket sync failed:', error);
      return false;
    }
  };

  const refreshOrdersFromServer = async () => {
    try {
      const response = await fetch('/api/orders.php', { cache: 'no-store', credentials: 'include' });
      const result = await response.json();
      if (!response.ok || result.success !== true || !Array.isArray(result.orders)) {
        throw new Error(result.error || 'Unable to load order history.');
      }
      store.syncServerOrders(result.orders as Order[]);
      const user = store.getCurrentUser();
      setOrders(user?.role === 'admin' ? store.getOrders() : user ? store.getUserOrders(user.id) : []);
      return true;
    } catch (error) {
      console.warn('[Orders] MySQL order history sync failed:', error);
      return false;
    }
  };

  const refreshDepositsFromServer = async () => {
    try {
      const response = await fetch('/api/deposits.php', { cache: 'no-store', credentials: 'include' });
      const result = await response.json();
      if (!response.ok || result.success !== true || !Array.isArray(result.deposits)) {
        throw new Error(result.error || 'Unable to load funding requests.');
      }
      store.syncServerDeposits(result.deposits as Deposit[]);
      setDeposits(store.getDeposits());
      return true;
    } catch (error) {
      console.warn('[Deposits] MySQL funding request sync failed:', error);
      return false;
    }
  };

  useEffect(() => {
    if (!currentUser?.id || (currentRoute !== 'admin' && currentRoute !== 'dashboard')) return;
    const refreshAdminData = () => {
      void Promise.all([
        refreshSupportTicketsFromServer(),
        refreshDepositsFromServer(),
        refreshOrdersFromServer()
      ]);
    };
    refreshAdminData();
    window.addEventListener('focus', refreshAdminData);

    // Keep admin queues and cross-user order history current while the panel is open.
    if (currentRoute === 'admin' && currentUser.role === 'admin') {
      const refreshTimer = window.setInterval(refreshAdminData, 15000);
      return () => {
        window.clearInterval(refreshTimer);
        window.removeEventListener('focus', refreshAdminData);
      };
    }
    return () => window.removeEventListener('focus', refreshAdminData);
  }, [currentUser?.id, currentUser?.role, currentRoute]);

  // Subscribe to store updates and enforce a 10-minute idle/away session timeout.
  useEffect(() => {
    const SESSION_TIMEOUT_MS = 10 * 60 * 1000;
    const LAST_ACTIVITY_KEY = 'sp_auth_last_activity';
    let unsubscribeFirebase: (() => void) | null = null;
    let expired = false;
    let lastStorageWrite = 0;

    const expireSession = async () => {
      if (expired) return;
      expired = true;
      try {
        localStorage.removeItem(LAST_ACTIVITY_KEY);
      } catch {}
      await Promise.allSettled([logoutPHP(), logoutFirebase()]);
      store.logout();
      setCurrentUser(null);
      setCurrentRoute('login');
      if (typeof window !== 'undefined') {
        try { sessionStorage.setItem('sp_force_login_after_timeout', '1'); } catch {}
        window.history.replaceState(
          { route: 'login', dashboardTab: 'dashboard', adminTab: 'overview' },
          '',
          window.location.pathname
        );
        window.location.reload();
      }
    };

    const checkSessionAge = () => {
      if (expired || !store.getCurrentUser()) return;
      let lastActivity = 0;
      try {
        lastActivity = Number(localStorage.getItem(LAST_ACTIVITY_KEY) || 0);
      } catch {}
      if (lastActivity > 0 && Date.now() - lastActivity >= SESSION_TIMEOUT_MS) {
        void expireSession();
      }
    };

    const markActivity = () => {
      if (expired || !store.getCurrentUser()) return;
      const now = Date.now();
      let lastActivity = now;
      try {
        lastActivity = Number(localStorage.getItem(LAST_ACTIVITY_KEY) || now);
      } catch {}
      if (now - lastActivity >= SESSION_TIMEOUT_MS) {
        void expireSession();
        return;
      }
      if (now - lastStorageWrite >= 1000) {
        try {
          localStorage.setItem(LAST_ACTIVITY_KEY, String(now));
        } catch {}
        lastStorageWrite = now;
      }
    };

    const unsubscribeStore = store.subscribe(() => {
      refreshData();
    });

    let startupLastActivity = 0;
    try {
      startupLastActivity = Number(localStorage.getItem(LAST_ACTIVITY_KEY) || 0);
    } catch {}

    if (
      startupLastActivity > 0 &&
      Date.now() - startupLastActivity >= SESSION_TIMEOUT_MS
    ) {
      void expireSession();
    } else {
      if (store.getCurrentUser() && !startupLastActivity) {
        try {
          localStorage.setItem(LAST_ACTIVITY_KEY, String(Date.now()));
        } catch {}
      }

      getPHPCurrentUser().then(async (res) => {
        if (expired) return;
        if (res.success && res.user) {
          try {
            localStorage.setItem(LAST_ACTIVITY_KEY, String(Date.now()));
          } catch {}
          const syncedUser = store.syncServerUser(res.user);
          setCurrentUser(syncedUser);
          refreshData();

          // The MySQL users table is authoritative for the admin user list.
          // Never rely on this device's cached/local user array for admin counts.
          if (syncedUser.role === 'admin') {
            const usersResult = await getPHPUsers();
            if (!expired && usersResult.success && Array.isArray(usersResult.users)) {
              store.syncServerUsers(usersResult.users);
              refreshData();
            }
          }

          await store.syncAccountsLogsOrders(syncedUser.id);
          refreshData();
        }
      }).catch(() => {});

      unsubscribeFirebase = onFirebaseAuthStateChanged((fbUser) => {
        if (expired) return;
        if (fbUser && fbUser.email) {
          try {
            localStorage.setItem(LAST_ACTIVITY_KEY, String(Date.now()));
          } catch {}
          const syncedUser = store.syncFirebaseUser(
            fbUser.uid,
            fbUser.email,
            fbUser.displayName || 'Surest Plug User',
            fbUser.photoURL || undefined
          );
          setCurrentUser(syncedUser);
          store.hydrateAuthenticatedUserFromFirestore(fbUser.uid).then(() => refreshData());
        }
        refreshData();
      });
    }

    const activityEvents = ['pointerdown', 'keydown', 'touchstart', 'scroll', 'click'];
    activityEvents.forEach((eventName) => {
      window.addEventListener(eventName, markActivity, { passive: true });
    });
    const interval = window.setInterval(checkSessionAge, 5000);
    const handleVisibilityChange = () => {
      if (document.visibilityState === 'visible') checkSessionAge();
    };
    document.addEventListener('visibilitychange', handleVisibilityChange);
    window.addEventListener('pageshow', checkSessionAge);

    refreshData();

    return () => {
      unsubscribeStore();
      if (unsubscribeFirebase) unsubscribeFirebase();
      activityEvents.forEach((eventName) => {
        window.removeEventListener(eventName, markActivity);
      });
      window.clearInterval(interval);
      document.removeEventListener('visibilitychange', handleVisibilityChange);
      window.removeEventListener('pageshow', checkSessionAge);
    };
  }, []);

  // Sync initial history state and listen for browser/Android back & forward button navigation (popstate)
  useEffect(() => {
    if (typeof window === 'undefined') return;

    // Initialize current history entry if not already set
    if (!window.history.state || !window.history.state.route) {
      window.history.replaceState(
        { route: currentRoute, dashboardTab, adminTab },
        '',
        window.location.pathname + window.location.search
      );
    }

    const handlePopState = (event: PopStateEvent) => {
      if (event.state && event.state.route) {
        const targetRoute = event.state.route;
        const targetDashTab = event.state.dashboardTab || 'dashboard';
        const targetAdminTab = event.state.adminTab || 'overview';

        setCurrentRoute(targetRoute);
        if (targetDashTab) setDashboardTab(targetDashTab);
        if (targetAdminTab) setAdminTab(targetAdminTab);
      } else {
        // Fallback if user navigates back to initial entry point
        setCurrentRoute('home');
      }
    };

    window.addEventListener('popstate', handlePopState);
    return () => {
      window.removeEventListener('popstate', handlePopState);
    };
  }, []);

  useEffect(() => {
    refreshData();
  }, [currentRoute, dashboardTab, adminTab]);

  // Handle route transitions with SP spinning loader & sync browser history for Android Back Button
  const handleNavigate = (route: string, params?: any) => {
    if (route === 'logout') {
      triggerLoading('Signing out of Surest Plug....', async () => {
        await Promise.allSettled([logoutPHP(), logoutFirebase()]);
        try { localStorage.removeItem('sp_auth_last_activity'); } catch {}
        store.logout();
        setCurrentUser(null);
        setCurrentRoute('home');
        if (typeof window !== 'undefined') {
          window.history.pushState({ route: 'home', dashboardTab: 'dashboard', adminTab: 'overview' }, '', window.location.pathname);
        }
      });
      return;
    }

    if (['dashboard', 'orders', 'custom-orders', 'wallet', 'fund', 'transactions', 'support', 'profile', 'referrals', 'referral', 'reseller-api', 'api'].includes(route)) {
      if (!currentUser) {
        setCurrentRoute('login');
        if (typeof window !== 'undefined') {
          window.history.pushState({ route: 'login' }, '', window.location.pathname);
        }
        return;
      }
      const targetDashTab = route === 'dashboard' 
        ? 'dashboard' 
        : (route === 'referrals' || route === 'referral' 
          ? 'referrals' 
          : (route === 'api' ? 'reseller-api' : route));
      setDashboardTab(targetDashTab);
      setCurrentRoute('dashboard');
      if (typeof window !== 'undefined') {
        window.history.pushState({ route: 'dashboard', dashboardTab: targetDashTab, adminTab }, '', window.location.pathname);
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }

    if (route === 'admin') {
      if (!currentUser || currentUser.role !== 'admin') {
        alert('Access restricted to administrators.');
        return;
      }
      const targetAdminTab = params?.tab || adminTab;
      if (params?.tab) {
        setAdminTab(params.tab);
      }
      setCurrentRoute('admin');
      if (typeof window !== 'undefined') {
        window.history.pushState({ route: 'admin', dashboardTab, adminTab: targetAdminTab }, '', window.location.pathname);
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }

    if (params?.search !== undefined) {
      setSearchQuery(params.search);
    }

    setCurrentRoute(route);
    if (typeof window !== 'undefined') {
      window.history.pushState({ route, dashboardTab, adminTab }, '', window.location.pathname);
    }
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  const triggerLoading = (message: string, callback: () => void | Promise<void>) => {
    setLoadingMessage(message);
    setIsLoading(true);

    // Watchdog timer: ensure loading state never locks the UI under any condition
    const watchdogTimer = setTimeout(() => {
      setIsLoading(false);
    }, 6000);

    setTimeout(async () => {
      try {
        await callback();
      } catch (err) {
        console.error('Action error:', err);
      } finally {
        clearTimeout(watchdogTimer);
        setIsLoading(false);
      }
    }, 400);
  };

  // Real Firebase Auth Handlers
  // MySQL/PHP email + password authentication
  const handleLogin = async (email: string, pass: string): Promise<boolean | string> => {
    try {
      const res = await loginWithPHP(email, pass);

      if (res.success && res.user) {
        try { localStorage.setItem('sp_auth_last_activity', String(Date.now())); } catch {}
        const syncedUser = store.syncServerUser(res.user);
        setCurrentUser(syncedUser);
        refreshData();
        setCurrentRoute(syncedUser.role === 'admin' ? 'admin' : 'dashboard');
        return true;
      }

      return res.error || 'Invalid email or password. Please verify your credentials.';
    } catch (err: any) {
      return err.message || 'Login failed. Please try again.';
    }
  };

  const handleRegister = async (
    name: string,
    email: string,
    pass: string,
    phone?: string,
    referralCode?: string
  ): Promise<boolean | string> => {
    try {
      const res = await registerWithPHP(name, email, pass, phone, referralCode);

      if (res.success && res.user) {
        try { localStorage.setItem('sp_auth_last_activity', String(Date.now())); } catch {}
        const syncedUser = store.syncServerUser(res.user);
        setCurrentUser(syncedUser);
        refreshData();
        setCurrentRoute('dashboard');
        return true;
      }

      return res.error || 'Registration failed. Please check your information.';
    } catch (err: any) {
      return err.message || 'Registration failed. Please try again.';
    }
  };

  const handleGoogleAuth = async () => {
    triggerLoading('Connecting to Google....', async () => {
      try {
        const res = await loginWithGoogle();
        if (res.success && res.user && res.user.email) {
          const syncedUser = store.syncFirebaseUser(
            res.user.uid,
            res.user.email,
            res.user.displayName || 'Surest Plug User',
            res.user.photoURL || undefined
          );
          setCurrentUser(syncedUser);
        store.hydrateAuthenticatedUserFromFirestore(res.user.uid).then(() => refreshData());
          refreshData();
          setCurrentRoute(syncedUser.role === 'admin' ? 'admin' : 'dashboard');
        } else if (res.error) {
          alert(res.error);
        }
      } catch (err: any) {
        alert(err.message || 'Google authentication encountered an error.');
      }
    });
  };

  // Marketplace & Quick Purchase Handler
  const handleQuickBuy = (product: Product) => {
    if (!currentUser) {
      setCurrentRoute('login');
      return;
    }

    if (product.availability === 'out_of_stock') {
      alert('This ready-made website is currently out of stock.');
      return;
    }

    if (currentUser.balance < product.price) {
      setDashboardTab('fund');
      setCurrentRoute('dashboard');
      return;
    }

    triggerLoading('Processing order....', () => {
      const res = store.purchaseProduct(currentUser.id, product.id);
      if (res.order) {
        refreshData();
        setCelebrationOrder(res.order);
        setShowCelebrationToast(true);
        if (res.referralUnlockedNow && res.referralCode) {
          const freshUser = store.getCurrentUser();
          if (freshUser) {
            setMilestoneCelebration({ user: freshUser, code: res.referralCode });
          }
        }
        setDashboardTab('orders');
        setCurrentRoute('dashboard');
      } else if (res.error) {
        alert(res.error);
      }
    });
  };

  // Custom Website Request Handler
  const handleCustomOrderSubmit = (formData: any) => {
    if (!currentUser) return;
    triggerLoading('Submitting custom development brief....', () => {
      const req = store.createCustomOrder(currentUser.id, formData);
      refreshData();
      alert(`✅ Custom Website Request Submitted!\nReference: ${req.request_reference}\nOur engineering team will review your specifications.`);
      setDashboardTab('custom-orders');
      setCurrentRoute('dashboard');
    });
  };

  // SMM Boosting Order Handler (FollowSPanel API)
  const handleSmmOrderSubmit = (platform: string, serviceName: string, targetLink: string, quantity: number, price: number, serviceId?: number | string, ratePer1k?: number) => {
    if (!currentUser) return;
    triggerLoading('Dispatching FollowSPanel SMM order....', async () => {
      const res = await store.submitFollowSPanelBoostingOrder(currentUser.id, serviceId || 1, serviceName, platform, targetLink, quantity, price, ratePer1k);
      if (!res.success || res.error) {
        alert(res.error || 'Social media services are temporarily unavailable. Please try again later.');
      } else if (res.order) {
        refreshData();
        setCelebrationOrder(res.order);
        setShowCelebrationToast(true);
        setDashboardTab('orders');
        setCurrentRoute('dashboard');
      }
    });
  };

  // Manual bank funding requests are written to MySQL so every Admin session can review them.
  const handleDepositSubmit = async (
    amount: number, method: string, reference?: string, proof?: string
  ): Promise<string> => {
    if (!currentUser) throw new Error('Please sign in again before submitting a funding request.');
    if (!amount || !Number.isFinite(amount) || amount < 1000) throw new Error('Minimum funding amount is ₦1,000.');
    setLoadingMessage('Submitting deposit for review....');
    setIsLoading(true);
    try {
      const response = await fetch('/api/deposits.php', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          amount,
          payment_method: method,
          payment_reference: reference || '',
          proof_image: proof || ''
        })
      });
      const result = await response.json();
      if (!response.ok || result.success !== true || !result.deposit) {
        throw new Error(result.error || 'Funding request could not be submitted.');
      }
      const savedDeposit = store.syncPendingDepositFromServer(result.deposit as Deposit, currentUser.firebase_uid);
      refreshData();
      setDeposits(store.getDeposits());
      setDashboardTab('transactions');
      setCurrentRoute('dashboard');
      return savedDeposit.deposit_reference;
    } finally {
      setIsLoading(false);
    }
  };

  // Support Ticket Handlers
  const handleCreateSupportTicket = (
    subject: string, 
    message: string, 
    messageType: 'text' | 'voice' = 'text', 
    audioData?: string, 
    audioDuration?: number
  ) => {
    if (!currentUser) return;
    triggerLoading('Submitting support request....', async () => {
      try {
        const response = await fetch('/api/support.php', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ subject, message, message_type: messageType, audio_data: audioData, audio_duration: audioDuration })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) throw new Error(result.error || 'Support ticket could not be submitted.');
        await refreshSupportTicketsFromServer();
        alert('Support ticket submitted! An agent will respond promptly.');
      } catch (error: any) {
        alert(error?.message || 'Support ticket could not be submitted. Please try again.');
      }
    });
  };

  const handleReplySupportTicket = (
    ticketId: number, 
    message: string, 
    messageType: 'text' | 'voice' = 'text', 
    audioData?: string, 
    audioDuration?: number
  ) => {
    if (!currentUser) return;
    triggerLoading('Sending response....', async () => {
      try {
        const response = await fetch('/api/support.php?action=reply', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ ticket_id: ticketId, message, message_type: messageType, audio_data: audioData, audio_duration: audioDuration })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) throw new Error(result.error || 'Reply could not be sent.');
        await refreshSupportTicketsFromServer();
      } catch (error: any) {
        alert(error?.message || 'Reply could not be sent. Please try again.');
      }
    });
  };

  const handleUpdateProfile = (updates: Partial<User>) => {
    if (!currentUser) return;
    triggerLoading('Updating profile....', () => {
      store.updateProfile(currentUser.id, updates);
      refreshData();
      alert('Profile updated successfully!');
    });
  };

  // Admin Action Handlers
  const handleAddProduct = (prodData: Partial<Product>) => {
    triggerLoading('Saving ready-made website to MySQL catalog....', () => {
      store.addProduct(prodData);
      refreshData();
      alert('✅ Ready-made website product successfully added to MySQL database!');
    });
  };

  const handleUpdateProduct = (productId: number, prodData: Partial<Product>) => {
    triggerLoading('Updating ready-made website in database....', () => {
      const res = store.updateProduct(productId, prodData);
      if (res.success) {
        refreshData();
        alert('✅ Ready-made website product updated successfully!');
      } else {
        alert(res.error || 'Failed to update product.');
      }
    });
  };

  const handleDeleteProduct = (productId: number) => {
    if (confirm('Are you sure you want to remove this product from the marketplace?')) {
      triggerLoading('Removing product....', () => {
        store.deleteProduct(productId);
        refreshData();
      });
    }
  };

  const handleAdjustUserBalance = (userId: number, amount: number, type: 'credit' | 'debit', reason: string) => {
    triggerLoading('Auditing balance adjustment....', async () => {
      const result = await store.adjustUserBalance(userId, amount, type, reason);
      refreshData();
      if (result.success) {
        alert(`User balance ${type === 'credit' ? 'credited' : 'debited'} successfully with audit log!`);
      } else {
        alert(result.error || 'Wallet adjustment failed. No balance was changed.');
      }
    });
  };

  const handleApproveDeposit = (depositId: number) => {
    triggerLoading('Approving deposit and crediting user....', async () => {
      try {
        const response = await fetch('/api/deposits.php?action=approve', {
          method: 'POST', credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ deposit_id: depositId })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true || !result.deposit) {
          throw new Error(result.error || 'Failed to approve deposit.');
        }
        store.syncApprovedDepositFromServer(result.deposit as Deposit);
        const usersResult = await getPHPUsers();
        if (usersResult.success && Array.isArray(usersResult.users)) store.syncServerUsers(usersResult.users);
        await refreshDepositsFromServer();
        refreshData();
        alert('Deposit approved and user wallet balance credited!');
      } catch (error: any) {
        alert(error?.message || 'Failed to approve deposit. No wallet balance was changed.');
      }
    });
  };

  const handleRejectDeposit = (depositId: number) => {
    triggerLoading('Rejecting deposit....', async () => {
      try {
        const response = await fetch('/api/deposits.php?action=reject', {
          method: 'POST', credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ deposit_id: depositId })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) {
          throw new Error(result.error || 'Failed to reject deposit.');
        }
        await refreshDepositsFromServer();
        refreshData();
      } catch (error: any) {
        alert(error?.message || 'Failed to reject deposit.');
      }
    });
  };

  const handleUpdateOrderStatus = (orderId: number, status: string) => {
    triggerLoading('Saving order status...', async () => {
      try {
        const response = await fetch('/api/orders.php?action=update-status', {
          method: 'POST', credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ order_id: orderId, status })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) throw new Error(result.error || 'Failed to update order status.');
        await refreshOrdersFromServer();
        refreshData();
      } catch (error: any) {
        alert(error?.message || 'Failed to update order status.');
      }
    });
  };

  const handleUpdateCustomOrderStatus = (requestId: number, status: string) => {
    triggerLoading('Updating custom request status....', () => {
      store.updateCustomOrderStatus(requestId, status);
      refreshData();
    });
  };

  const handleAdminTicketReply = (
    ticketId: number, 
    message: string, 
    messageType: 'text' | 'voice' = 'text', 
    audioData?: string, 
    audioDuration?: number
  ) => {
    if (!currentUser) return;
    triggerLoading('Submitting resolution....', async () => {
      try {
        const response = await fetch('/api/support.php?action=reply', {
          method: 'POST', credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ ticket_id: ticketId, message, message_type: messageType, audio_data: audioData, audio_duration: audioDuration })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) throw new Error(result.error || 'Support reply could not be sent.');
        await refreshSupportTicketsFromServer();
      } catch (error: any) {
        alert(error?.message || 'Support reply could not be sent. Please try again.');
      }
    });
  };

  const handleUpdateSupportTicketStatus = (
    ticketId: number,
    status: 'open' | 'in_progress' | 'answered' | 'closed'
  ) => {
    triggerLoading('Updating support ticket....', async () => {
      try {
        const response = await fetch('/api/support.php?action=status', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ ticket_id: ticketId, status })
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) {
          throw new Error(result.error || 'Support ticket status could not be saved.');
        }
        await refreshSupportTicketsFromServer();
      } catch (error: any) {
        alert(error?.message || 'Support ticket status could not be saved.');
      }
    });
  };

  const handleUpdateSettings = (newSettings: Partial<SystemSettings>) => {
    triggerLoading('Updating system settings....', () => {
      store.updateSettings(newSettings);
      refreshData();
    });
  };

  return (
    <div className="min-h-screen bg-slate-50 flex flex-col font-sans text-slate-900 selection:bg-blue-600 selection:text-white">
      
      {/* Global SP Loading Screen (Initial app state + action transitions) */}
      <SPLoader 
        isLoading={isInitialLoading || isLoading} 
        message={isInitialLoading ? 'Loading digital marketplace & services...' : loadingMessage} 
        isFullScreen={isInitialLoading}
      />

      {/* Global Coming Soon Modal */}
      <ComingSoonModal 
        isOpen={!!comingSoonService} 
        serviceName={comingSoonService || ''} 
        onClose={() => setComingSoonService(null)} 
      />

      {/* Sticky Top Header & Announcement Bar */}
      <div className="sticky top-0 z-40 w-full bg-white shadow-xs">
        <Header
          currentUser={currentUser}
          onNavigate={handleNavigate}
          onOpenComingSoon={(service) => setComingSoonService(service)}
          searchQuery={searchQuery}
          onSearchChange={setSearchQuery}
        />

        {/* Right-to-Left Scrolling Announcement Headline Bar */}
        <AnnouncementTicker onNavigate={handleNavigate} />
      </div>

      {/* Main Content Router */}
      <main className="flex-1">
        <ErrorBoundary fallbackTitle="Page Error" fallbackMessage="An error occurred while loading this page. Click below to return home.">
          {currentRoute === 'home' && (
            <HomePage
              products={products}
              currentUser={currentUser}
              onNavigate={handleNavigate}
              onOpenComingSoon={(service) => setComingSoonService(service)}
              onQuickBuy={handleQuickBuy}
            />
          )}

          {currentRoute === 'marketplace' && (
            <MarketplacePage
              products={products}
              currentUser={currentUser}
              initialSearch={searchQuery}
              onNavigate={handleNavigate}
              onQuickBuy={handleQuickBuy}
            />
          )}

          {currentRoute === 'custom-website' && (
            <CustomWebsitePage
              currentUser={currentUser}
              onSubmitCustomOrder={handleCustomOrderSubmit}
              onNavigate={handleNavigate}
            />
          )}

          {currentRoute === 'boosting' && (
            <BoostingPage
              currentUser={currentUser}
              onSubmitSmmOrder={handleSmmOrderSubmit}
              onNavigate={handleNavigate}
            />
          )}

          {(currentRoute === 'xclusive-tools' || currentRoute === 'xclusive-pictures' || currentRoute === 'xclusive-gift-packages') && <XclusiveToolsPage initialTab={currentRoute === 'xclusive-pictures' ? 'picture' : currentRoute === 'xclusive-gift-packages' ? 'gift_package' : 'tool'} currentUser={currentUser} onNavigate={handleNavigate} onPurchaseComplete={async () => { await refreshOrdersFromServer(); const fresh = await getPHPCurrentUser(); if (fresh.success && fresh.user) { const synced = store.syncServerUser(fresh.user); setCurrentUser(synced); } }} />}

          {(currentRoute === 'social-logs' || currentRoute === 'logs' || currentRoute === 'accounts') && (
            <SocialMediaLogsPage
              currentUser={currentUser}
              onNavigate={handleNavigate}
              onRequireAuth={() => handleNavigate('login')}
            />
          )}

          {(currentRoute === 'international-numbers' || currentRoute === 'numbers' || currentRoute === 'otp') && (
            <InternationalNumbersPage
              currentUser={currentUser}
              onNavigate={handleNavigate}
              onRequireAuth={() => handleNavigate('login')}
            />
          )}

          {currentRoute === 'dashboard' && (
            currentUser ? (
              <DashboardPage
                currentUser={currentUser}
                orders={orders}
                transactions={transactions}
                deposits={deposits}
                customOrders={customOrders}
                supportTickets={supportTickets}
                activeTab={dashboardTab}
                onTabChange={setDashboardTab}
                onNavigate={handleNavigate}
                onSubmitDeposit={handleDepositSubmit}
                onCreateSupportTicket={handleCreateSupportTicket}
                onReplySupportTicket={handleReplySupportTicket}
                onUpdateProfile={handleUpdateProfile}
              />
            ) : (
              <AuthPage
                mode="login"
                onLogin={handleLogin}
                onRegister={handleRegister}
                onGoogleAuth={handleGoogleAuth}
                onNavigate={handleNavigate}
              />
            )
          )}

          {currentRoute === 'admin' && (
            currentUser?.role === 'admin' ? (
              <AdminDashboardPage
                currentUser={currentUser}
                users={usersList}
                products={products}
                orders={orders}
                transactions={transactions}
                deposits={deposits}
                customOrders={customOrders}
                supportTickets={supportTickets}
                settings={settings}
                activeTab={adminTab}
                onTabChange={setAdminTab}
                onNavigate={handleNavigate}
                onAddProduct={handleAddProduct}
                onUpdateProduct={handleUpdateProduct}
                onDeleteProduct={handleDeleteProduct}
                onAdjustUserBalance={handleAdjustUserBalance}
                onApproveDeposit={handleApproveDeposit}
                onRejectDeposit={handleRejectDeposit}
                onRefreshDeposits={() => { void refreshDepositsFromServer(); }}
                onUpdateOrderStatus={handleUpdateOrderStatus}
                onUpdateCustomOrderStatus={handleUpdateCustomOrderStatus}
                onUpdateSupportTicketStatus={handleUpdateSupportTicketStatus}
                onReplyTicket={handleAdminTicketReply}
                onUpdateSettings={handleUpdateSettings}
              />
            ) : (
              <AuthPage
                mode="login"
                onLogin={handleLogin}
                onRegister={handleRegister}
                onGoogleAuth={handleGoogleAuth}
                onNavigate={handleNavigate}
              />
            )
          )}

          {(currentRoute === 'login' || currentRoute === 'register') && (
            <AuthPage
              mode={currentRoute}
              onLogin={handleLogin}
              onRegister={handleRegister}
              onGoogleAuth={handleGoogleAuth}
              onNavigate={handleNavigate}
            />
          )}

          {['about', 'how-it-works', 'contact', 'terms', 'privacy', 'refund'].includes(currentRoute) && (
            <StaticPage
              pageType={currentRoute as any}
              onNavigate={handleNavigate}
              onOpenComingSoon={(service) => setComingSoonService(service)}
              whatsappNumber={settings.whatsapp_number || settings.contact_whatsapp || '+2348141853557'}
              whatsappMessage={settings.whatsapp_message || 'Hello Surest Plug Support, I need assistance with my account / order.'}
            />
          )}

          {currentRoute === 'deploy-zip' && (
            <DeploymentZipPage onNavigate={handleNavigate} />
          )}

          {/* Ultimate Fallback: if route is unknown, render Home */}
          {!['home', 'marketplace', 'custom-website', 'boosting', 'xclusive-tools', 'xclusive-pictures', 'xclusive-gift-packages', 'social-logs', 'logs', 'accounts', 'international-numbers', 'numbers', 'otp', 'dashboard', 'admin', 'login', 'register', 'about', 'how-it-works', 'contact', 'terms', 'privacy', 'refund', 'deploy-zip'].includes(currentRoute) && (
            <HomePage
              products={products}
              currentUser={currentUser}
              onNavigate={handleNavigate}
              onOpenComingSoon={(service) => setComingSoonService(service)}
              onQuickBuy={handleQuickBuy}
            />
          )}
        </ErrorBoundary>
      </main>

      {/* Footer with working links to policies & floating WhatsApp support */}
      <Footer
        onNavigate={handleNavigate}
        onOpenComingSoon={(service) => setComingSoonService(service)}
        whatsappNumber={settings.whatsapp_number || '+2348000000000'}
      />

      {/* Animated Purchase Celebration Toast */}
      <PurchaseCelebrationToast
        order={showCelebrationToast ? celebrationOrder : null}
        onClose={() => {
          setShowCelebrationToast(false);
        }}
        onViewOrder={() => {
          setShowCelebrationToast(false);
          setShowCelebrationModal(true);
        }}
      />

      {/* Full Purchase Celebration Modal (Accessible from Toast or Direct trigger) */}
      <PurchaseCelebrationModal
        isOpen={showCelebrationModal}
        order={celebrationOrder}
        onClose={() => setShowCelebrationModal(false)}
        onViewOrder={() => {
          setShowCelebrationModal(false);
          setDashboardTab('orders');
          setCurrentRoute('dashboard');
        }}
      />

      {/* Automatic Milestone 10/10 Purchases Referral Unlock Celebration Modal */}
      {milestoneCelebration && (
        <MilestoneCelebrationModal
          isOpen={!!milestoneCelebration}
          user={milestoneCelebration.user}
          referralCode={milestoneCelebration.code}
          onClose={() => setMilestoneCelebration(null)}
          onGoToReferralDashboard={() => {
            setMilestoneCelebration(null);
            setDashboardTab('referrals');
            setCurrentRoute('dashboard');
          }}
        />
      )}

    </div>
  );
};

export default App;
