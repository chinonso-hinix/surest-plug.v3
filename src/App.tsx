/**
 * Surest Plug - Main React Application
 * Full-featured digital marketplace for Ready-Made Websites, Custom Development, and SMM Boosting.
 * Direct real Firebase Authentication + FollowSPanel SMM integration.
 * Deployable on InfinityFree (PHP 8.x + MySQL backend + Vite React SPA).
 */

import React, { useState, useEffect } from 'react';
import { store } from './lib/store';
import { 
  loginWithGoogle,
  logoutFirebase,
  onFirebaseAuthStateChanged
} from './lib/firebase';
import { User, Product, Order, Transaction, Deposit, CustomOrder, SupportTicket, SystemSettings } from './types';
import { loginWithPHP, registerWithPHP, getPHPCurrentUser, syncFirebaseWithPHP } from './lib/phpAuth';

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
import { InternationalNumbersPage } from './pages/InternationalNumbersPage';
import { DashboardPage } from './pages/DashboardPage';
import { AdminDashboardPage } from './pages/AdminDashboardPage';
import { AuthPage } from './pages/AuthPages';
import { StaticPage } from './pages/StaticPages';
import { DeploymentZipPage } from './pages/DeploymentZipPage';

const PUBLIC_ROUTE_PATHS: Record<string, string> = {
  home: '/',
  dashboard: '/dashboard',
  admin: '/admin',
  login: '/login',
  register: '/register',
  marketplace: '/marketplace',
  'custom-website': '/custom-website',
  boosting: '/boosting',
  'international-numbers': '/international-numbers',
  'social-logs': '/social-logs'
};

const PUBLIC_PATH_ROUTES: Record<string, string> = Object.fromEntries(
  Object.entries(PUBLIC_ROUTE_PATHS).map(([route, path]) => [path, route])
);

const routeFromPathname = (pathname: string): string => {
  const normalized = pathname.length > 1 ? pathname.replace(/\/+$/, '') : pathname;
  return PUBLIC_PATH_ROUTES[normalized] || (['/dashboard', '/admin', '/login', '/register'].includes(normalized) ? normalized.slice(1) : 'home');
};

const pathForRoute = (route: string): string =>
  PUBLIC_ROUTE_PATHS[route] || (['dashboard', 'admin', 'login', 'register'].includes(route) ? `/${route}` : window.location.pathname);

const PUBLIC_PAGE_METADATA: Record<string, { title: string; description: string; canonical: string }> = {
  home: {
    title: 'Surest Plug | Websites, Digital Services & Online Marketplace',
    description: 'Explore ready-made websites, custom website development, social media growth services, social media accounts and logs, and international verification numbers at Surest Plug.',
    canonical: 'https://surestplug.is-great.net/'
  },
  marketplace: {
    title: 'Ready-Made Websites Marketplace | Surest Plug',
    description: 'Browse production-ready websites, landing pages and web applications available from the Surest Plug marketplace.',
    canonical: 'https://surestplug.is-great.net/marketplace'
  },
  'custom-website': {
    title: 'Custom Website Development | Surest Plug',
    description: 'Request a custom business website, e-commerce platform, portfolio, landing page or tailored web application from Surest Plug.',
    canonical: 'https://surestplug.is-great.net/custom-website'
  },
  boosting: {
    title: 'Social Media Growth & Boosting Services | Surest Plug',
    description: 'Explore social media growth services for Instagram, TikTok, YouTube, X and Telegram through Surest Plug.',
    canonical: 'https://surestplug.is-great.net/boosting'
  },
  'international-numbers': {
    title: 'International Virtual Numbers & SMS Verification | Surest Plug',
    description: 'Browse international virtual numbers for SMS and OTP verification across supported online services at Surest Plug.',
    canonical: 'https://surestplug.is-great.net/international-numbers'
  },
  'social-logs': {
    title: 'Social Media Accounts & Logs Marketplace | Surest Plug',
    description: 'Browse available social media accounts and digital account products through the Surest Plug marketplace.',
    canonical: 'https://surestplug.is-great.net/social-logs'
  }
};

export const App: React.FC = () => {
  // Navigation & UI State
  const [currentRoute, setCurrentRoute] = useState<string>(() => typeof window === 'undefined' ? 'home' : routeFromPathname(window.location.pathname));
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
  const [adminTodaySales, setAdminTodaySales] = useState<number | null>(null);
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
        setAdminTodaySales(store.getAdminTodaySales());
        setDeposits(store.getDeposits());
        setCustomOrders(store.getCustomOrders());
        setSupportTickets(store.getSupportTickets());
        setUsersList(store.getAllUsers());
      } else {
        setOrders(store.getUserOrders(user.id));
        setTransactions(store.getUserTransactions(user.id));
        setAdminTodaySales(null);
        setDeposits(store.getUserDeposits(user.id));
        setCustomOrders(store.getUserCustomOrders(user.id));
        setSupportTickets(store.getUserSupportTickets(user.id));
        setUsersList([]);
      }
    } else {
      setOrders([]);
      setTransactions([]);
      setAdminTodaySales(null);
      setDeposits([]);
      setCustomOrders([]);
      setSupportTickets([]);
      setUsersList([]);
    }
  };

  // Restore and verify the authoritative PHP/MySQL session before using cached account data.
  useEffect(() => {
    const unsubscribeStore = store.subscribe(() => refreshData());
    let active = true;
    let unsubscribeFirebase: (() => void) | null = null;

    const applyServerUser = async (serverUser: User) => {
      const syncedUser = store.syncServerUser(serverUser);
      if (serverUser.firebase_uid) {
        await store.hydrateAuthenticatedUserFromFirestore(
          String(serverUser.firebase_uid),
          Number(serverUser.id)
        );
      }
      if (!active) return;
      setCurrentUser(syncedUser);
      refreshData();
    };

    const restoreSession = async () => {
      try {
        const res = await getPHPCurrentUser();
        if (!active) return;
        if (res.success && res.user) {
          await applyServerUser(res.user);
          return;
        }
      } catch (error) {
        console.warn('PHP session restore failed; checking Firebase session.', error);
      }

      // A persisted Google session can re-establish the PHP session after expiry.
      unsubscribeFirebase = onFirebaseAuthStateChanged(async (firebaseUser, idToken) => {
        if (!active) return;
        if (firebaseUser && idToken) {
          const sync = await syncFirebaseWithPHP(idToken);
          if (sync.success && sync.user) {
            await applyServerUser(sync.user);
            return;
          }
          console.error('Firebase-to-MySQL session restore failed:', sync.error);
        }

        // Do not leave a cached admin/customer session active without a valid server session.
        if (store.getCurrentUser()) {
          store.logout();
          setCurrentUser(null);
          if (['admin', 'dashboard'].includes(currentRoute)) setCurrentRoute('login');
          refreshData();
        }
      });
    };

    refreshData();
    void restoreSession();

    return () => {
      active = false;
      unsubscribeStore();
      unsubscribeFirebase?.();
    };
  }, []);

  // Load administrator users and support tickets from the authoritative MySQL backend.
  const loadAdminUsersFromServer = async () => {
    if (store.getCurrentUser()?.role !== 'admin') return;
    try {
      const response = await fetch('/api/auth.php?action=users', {
        credentials: 'include',
        cache: 'no-store'
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.success || !Array.isArray(data.users)) {
        console.error('Admin users load failed:', data.error || response.statusText);
        return;
      }
      store.syncServerUsers(data.users as User[]);
      setUsersList(store.getAllUsers());
    } catch (error) {
      console.error('Admin users request failed:', error);
    }
  };

  const loadSupportTicketsFromServer = async () => {
    if (!store.getCurrentUser()) return;
    try {
      const response = await fetch('/api/support.php', {
        credentials: 'include',
        cache: 'no-store'
      });
      const data = await response.json().catch(() => ({}));
      if (!response.ok || !data.success || !Array.isArray(data.tickets)) {
        console.error('Support tickets load failed:', data.error || response.statusText);
        return;
      }
      store.syncServerSupportTickets(data.tickets as SupportTicket[]);
      setSupportTickets(store.getSupportTickets());
    } catch (error) {
      console.error('Support tickets request failed:', error);
    }
  };

  useEffect(() => {
    if (currentUser?.role !== 'admin') return;
    void loadAdminUsersFromServer();
    const timer = window.setInterval(() => { void loadAdminUsersFromServer(); }, 10000);
    return () => window.clearInterval(timer);
  }, [currentUser?.id, currentUser?.role]);

  useEffect(() => {
    if (!currentUser) return;
    void loadSupportTicketsFromServer();
    const timer = window.setInterval(() => { void loadSupportTicketsFromServer(); }, 5000);
    return () => window.clearInterval(timer);
  }, [currentUser?.id, currentUser?.role]);

  // Sync initial history state and listen for browser/Android back & forward button navigation (popstate)
  useEffect(() => {
    if (typeof window === 'undefined') return;

    // Initialize current history entry if not already set
    if (!window.history.state || !window.history.state.route) {
      window.history.replaceState(
        { route: routeFromPathname(window.location.pathname), dashboardTab, adminTab },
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
        setCurrentRoute(routeFromPathname(window.location.pathname));
      }
    };

    window.addEventListener('popstate', handlePopState);
    return () => {
      window.removeEventListener('popstate', handlePopState);
    };
  }, []);

  // Keep public-page metadata aligned with the addressable URL for crawlers and link previews.
  useEffect(() => {
    const metadata = PUBLIC_PAGE_METADATA[currentRoute];
    if (!metadata || typeof document === 'undefined') return;
    document.title = metadata.title;
    let description = document.querySelector('meta[name="description"]') as HTMLMetaElement | null;
    if (!description) {
      description = document.createElement('meta');
      description.name = 'description';
      document.head.appendChild(description);
    }
    description.content = metadata.description;
    let canonical = document.querySelector('link[rel="canonical"]') as HTMLLinkElement | null;
    if (!canonical) {
      canonical = document.createElement('link');
      canonical.rel = 'canonical';
      document.head.appendChild(canonical);
    }
    canonical.href = metadata.canonical;
    const setMeta = (selector: string, attribute: 'name' | 'property', key: string, value: string) => {
      let element = document.querySelector(selector) as HTMLMetaElement | null;
      if (!element) {
        element = document.createElement('meta');
        element.setAttribute(attribute, key);
        document.head.appendChild(element);
      }
      element.content = value;
    };
    setMeta('meta[property="og:title"]', 'property', 'og:title', metadata.title);
    setMeta('meta[property="og:description"]', 'property', 'og:description', metadata.description);
    setMeta('meta[property="og:url"]', 'property', 'og:url', metadata.canonical);
    setMeta('meta[name="twitter:title"]', 'name', 'twitter:title', metadata.title);
    setMeta('meta[name="twitter:description"]', 'name', 'twitter:description', metadata.description);
  }, [currentRoute]);

  useEffect(() => {
    refreshData();
  }, [currentRoute, dashboardTab, adminTab]);

  useEffect(() => {
    void store.fetchSiteSettings();
  }, [currentUser?.id, currentUser?.role]);

  // Refresh durable Accounts & Logs history whenever an authenticated customer
  // enters or changes dashboard sections; the server scopes records to the session.
  useEffect(() => {
    if (!currentUser) return;
    const syncDashboardLedger = async () => {
      if (currentUser.role === 'admin') await Promise.all([store.fetchAdminServerTransactions(), store.fetchWalletDeposits()]);
      else await Promise.all([store.fetchUserLogsPollOrders(), store.fetchUserServerTransactions(), store.fetchWalletDeposits()]);
      refreshData();
    };
    void syncDashboardLedger();
  }, [currentUser?.id, currentUser?.role, currentRoute, dashboardTab]);

  // Keep the admin sales ledger current while the dashboard is open.
  // The server ledger is re-read every 15 seconds; this also refreshes the
  // displayed Lagos-day total shortly after midnight.
  useEffect(() => {
    if (!currentUser || currentUser.role !== 'admin') return;
    let active = true;
    const syncAdminLedger = async () => {
      await Promise.all([
        store.fetchAdminServerTransactions(),
        store.fetchWalletDeposits()
      ]);
      if (active) refreshData();
    };
    const timer = window.setInterval(() => { void syncAdminLedger(); }, 15000);
    return () => {
      active = false;
      window.clearInterval(timer);
    };
  }, [currentUser?.id, currentUser?.role]);

  // Handle route transitions with SP spinning loader & sync browser history for Android Back Button
  const handleNavigate = (route: string, params?: any) => {
    if (route === 'logout') {
      triggerLoading('Signing out of Surest Plug....', async () => {
        await logoutFirebase();
        store.logout();
        setCurrentUser(null);
        setCurrentRoute('home');
        if (typeof window !== 'undefined') {
          window.history.pushState({ route: 'home', dashboardTab: 'dashboard', adminTab: 'overview' }, '', '/');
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
        window.history.pushState({ route: 'dashboard', dashboardTab: targetDashTab, adminTab }, '', '/dashboard');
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
        window.history.pushState({ route: 'admin', dashboardTab, adminTab: targetAdminTab }, '', '/admin');
      }
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }

    if (params?.search !== undefined) {
      setSearchQuery(params.search);
    }

    setCurrentRoute(route);
    if (typeof window !== 'undefined') {
      window.history.pushState({ route, dashboardTab, adminTab }, '', pathForRoute(route));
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
        const syncedUser = store.syncServerUser(res.user);
        if (res.user.firebase_uid) {
          await store.hydrateAuthenticatedUserFromFirestore(
            String(res.user.firebase_uid),
            Number(res.user.id)
          );
        }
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
        if (res.success && res.user && res.idToken) {
          const sync = await syncFirebaseWithPHP(res.idToken);
          if (!sync.success || !sync.user) {
            alert(sync.error || 'Unable to link this Google account to your Surest Plug account.');
            return;
          }
          const syncedUser = store.syncServerUser(sync.user);
          await store.hydrateAuthenticatedUserFromFirestore(
            String(res.user.uid),
            Number(syncedUser.id)
          );
          setCurrentUser(syncedUser);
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

  // Deposit Submit Handler
  const handleDepositSubmit = (amount: number, method: string, reference?: string, proof?: string) => {
    if (!currentUser) return;
    if (!amount || isNaN(amount) || amount < 1000) {
      alert('Minimum funding amount is ₦1,000.');
      return;
    }
    triggerLoading('Submitting deposit for review....', async () => {
      const res = await store.createDeposit(currentUser.id, amount, method, reference, proof);
      if (!res.success) {
        alert(res.error || 'Deposit request could not be submitted.');
        return;
      }
      refreshData();
      setDashboardTab('transactions');
      setCurrentRoute('dashboard');
    });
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
          method: 'POST',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            subject,
            message,
            message_type: messageType,
            audio_data: audioData || null,
            audio_duration: audioDuration || 0
          })
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) throw new Error(data.error || 'Failed to submit support request.');
        await loadSupportTicketsFromServer();
        alert('Support ticket submitted! An agent will respond promptly.');
      } catch (error) {
        console.error('Support ticket submission failed:', error);
        alert(error instanceof Error ? error.message : 'Unable to submit support request.');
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
          method: 'POST',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            ticket_id: ticketId,
            message,
            message_type: messageType,
            audio_data: audioData || null,
            audio_duration: audioDuration || 0
          })
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) throw new Error(data.error || 'Failed to send support reply.');
        await loadSupportTicketsFromServer();
      } catch (error) {
        console.error('Support reply failed:', error);
        alert(error instanceof Error ? error.message : 'Unable to send support reply.');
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
    triggerLoading('Updating authoritative wallet balance....', async () => {
      const result = await store.adjustUserBalance(userId, amount, type, reason);
      await refreshData();
      if (result.success) {
        alert(`User balance ${type === 'credit' ? 'credited' : 'debited'} successfully.`);
      } else {
        alert(result.error || 'Wallet adjustment failed. No balance was changed.');
      }
    });
  };

  const handleApproveDeposit = (depositId: number) => {
    triggerLoading('Approving deposit and crediting user....', async () => {
      const res = await store.approveDeposit(depositId);
      refreshData();
      if (res.success) {
        alert('Deposit approved and user wallet balance credited!');
      } else {
        alert(res.error || 'Failed to approve deposit.');
      }
    });
  };

  const handleRejectDeposit = (depositId: number) => {
    triggerLoading('Rejecting deposit....', async () => {
      const res = await store.rejectDeposit(depositId);
      refreshData();
      if (!res.success) alert(res.error || 'Failed to reject deposit.');
    });
  };

  const handleUpdateOrderStatus = (orderId: number, status: string) => {
    triggerLoading('Updating order status....', () => {
      store.updateOrderStatus(orderId, status);
      refreshData();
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
    if (!currentUser || currentUser.role !== 'admin') return;
    triggerLoading('Submitting resolution....', async () => {
      try {
        const response = await fetch('/api/support.php?action=reply', {
          method: 'POST',
          credentials: 'include',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            ticket_id: ticketId,
            message,
            message_type: messageType,
            audio_data: audioData || null,
            audio_duration: audioDuration || 0
          })
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.success) throw new Error(data.error || 'Failed to send admin reply.');
        await loadSupportTicketsFromServer();
      } catch (error) {
        console.error('Admin support reply failed:', error);
        alert(error instanceof Error ? error.message : 'Unable to send admin reply.');
      }
    });
  };

  const handleUpdateSettings = async (newSettings: Partial<SystemSettings>): Promise<void> => {
    setLoadingMessage('Updating system settings....');
    setIsLoading(true);
    try {
      const result = await store.updateSettings(newSettings);
      if (!result.success) throw new Error(result.error || 'System settings could not be saved.');
      refreshData();
    } finally {
      setIsLoading(false);
    }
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
                adminTodaySales={adminTodaySales}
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
                onUpdateOrderStatus={handleUpdateOrderStatus}
                onUpdateCustomOrderStatus={handleUpdateCustomOrderStatus}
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
          {!['home', 'marketplace', 'custom-website', 'boosting', 'social-logs', 'logs', 'accounts', 'international-numbers', 'numbers', 'otp', 'dashboard', 'admin', 'login', 'register', 'about', 'how-it-works', 'contact', 'terms', 'privacy', 'refund', 'deploy-zip'].includes(currentRoute) && (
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
