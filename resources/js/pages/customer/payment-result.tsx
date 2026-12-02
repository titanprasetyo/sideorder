import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowsClockwise,
    CheckCircle,
    Clock,
    Money,
    QrCode,
    Receipt,
    WarningCircle,
} from '@phosphor-icons/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import {
    LAST_PAYMENT_ORDER_STORAGE_KEY,
    PAYMENT_RESULT_MESSAGE_TYPE,
    type CustomerPaymentSession,
} from '@/components/customer/InAppPaymentPanel';
import { getOrderPaymentSummary } from '@/lib/order-batches';
import { playOrderChime } from '@/lib/order-chime';
import { notifyRealtimeSync } from '@/lib/realtime-sync';
import { cn } from '@/lib/utils';

type ResolvedState =
    | 'paid'
    | 'pending_verification'
    | 'cancelled'
    | 'expired'
    | 'failed'
    | 'not_found';

interface OrderItem {
    id: number;
    menu_name: string;
    quantity: number;
    status?: 'active' | 'rejected';
    total_price: string;
}

interface Order {
    id: number;
    order_number: string;
    customer_name: string;
    subtotal: string;
    total_amount: string;
    order_status:
        | 'pending'
        | 'processing'
        | 'ready'
        | 'completed'
        | 'cancelled';
    payment_status: 'unpaid' | 'paid' | 'failed' | 'refunded';
    payment_method: string | null;
    settled_amount?: number;
    unpaid_balance?: number;
    table: {
        id: number;
        table_number: string;
        name: string | null;
        qr_token: string;
    };
    items: OrderItem[];
}

interface Props {
    intent: 'success' | 'cancel';
    resolvedState: ResolvedState;
    statusMessage?: string | null;
    order: Order | null;
    paymentSession: CustomerPaymentSession | null;
    paymentGateway?: {
        label?: string;
    };
    paymentPolicy?: {
        allow_cash: boolean;
        allow_digital?: boolean;
        expiry_minutes: number;
    };
}

function getCsrfHeaders(): Record<string, string> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };

    if (typeof document === 'undefined') {
        return headers;
    }

    const metaToken = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute('content');
    if (metaToken) {
        headers['X-CSRF-TOKEN'] = metaToken;
    }

    const xsrfMatch = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (xsrfMatch?.[1]) {
        try {
            headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfMatch[1]);
        } catch {
            headers['X-XSRF-TOKEN'] = xsrfMatch[1];
        }
    }

    return headers;
}

export default function CustomerPaymentResultPage({
    intent,
    resolvedState,
    statusMessage = null,
    order,
    paymentSession,
    paymentGateway,
    paymentPolicy = {
        allow_cash: true,
        allow_digital: true,
        expiry_minutes: 15,
    },
}: Props) {
    const [currentState, setCurrentState] =
        useState<ResolvedState>(resolvedState);
    const [message, setMessage] = useState<string | null>(statusMessage);
    const [isEmbeddedChild, setIsEmbeddedChild] = useState(false);
    const [isChecking, setIsChecking] = useState(false);
    const [isGeneratingQris, setIsGeneratingQris] = useState(false);
    const [isSwitchingCash, setIsSwitchingCash] = useState(false);
    const [redirectSeconds, setRedirectSeconds] = useState(4);
    const notifiedPaidRef = useRef(false);

    useEffect(() => {
        setCurrentState(resolvedState);
        setMessage(statusMessage);
    }, [resolvedState, statusMessage]);

    // 1. Deteksi apakah halaman ini terbuka di dalam iframe In-App SideOrder -> beri sinyal ke parent (anti nested-page)
    useEffect(() => {
        if (typeof window === 'undefined') return;

        let inIframe = false;
        try {
            inIframe = window.self !== window.top;
        } catch {
            inIframe = true;
        }

        setIsEmbeddedChild(inIframe);

        if (inIframe && window.parent) {
            try {
                window.parent.postMessage(
                    {
                        type: PAYMENT_RESULT_MESSAGE_TYPE,
                        status: currentState,
                        intent,
                        order_number: order?.order_number ?? null,
                    },
                    window.location.origin,
                );
            } catch {
                // Abaikan jika parent tidak same-origin
            }
        }
    }, [currentState, intent, order?.order_number]);

    // 2. Fallback pemulihan order dari sessionStorage bila cookie sesi terlepas saat redirect lintas-domain
    useEffect(() => {
        if (typeof window === 'undefined' || order !== null) return;

        try {
            const url = new URL(window.location.href);
            if (url.searchParams.has('order_number')) {
                return;
            }

            const storedOrder = sessionStorage.getItem(
                LAST_PAYMENT_ORDER_STORAGE_KEY,
            );
            const guardKey = `sideorder_result_lookup_${intent}`;
            if (
                storedOrder &&
                storedOrder.trim() !== '' &&
                sessionStorage.getItem(guardKey) !== storedOrder
            ) {
                sessionStorage.setItem(guardKey, storedOrder);
                router.visit(
                    `/checkout/${intent}?order_number=${encodeURIComponent(storedOrder)}`,
                    { replace: true },
                );
            }
        } catch {
            // Abaikan error storage
        }
    }, [intent, order]);

    // 3. Bersihkan keranjang & bunyikan notifikasi saat status LUNAS
    useEffect(() => {
        if (typeof window === 'undefined' || !order) return;

        try {
            localStorage.removeItem(`sideorder_cart_${order.table.qr_token}`);
            sessionStorage.setItem(
                `sideorder_last_order_${order.table.qr_token}`,
                order.order_number,
            );
        } catch {
            // Abaikan error storage
        }

        if (currentState === 'paid' && !notifiedPaidRef.current) {
            notifiedPaidRef.current = true;
            notifyRealtimeSync('customer-order');
            try {
                if (
                    localStorage.getItem('sideline_customer_sound') !==
                    'disabled'
                ) {
                    playOrderChime();
                }
            } catch {
                // Abaikan error audio
            }
        }
    }, [currentState, order]);

    // 4. Auto-polling saat Return URL mendarat lebih cepat daripada settlement FCGateway
    useEffect(() => {
        if (
            !order ||
            currentState !== 'pending_verification' ||
            isEmbeddedChild
        ) {
            return;
        }

        let cancelled = false;
        let attempts = 0;

        const poll = async () => {
            attempts += 1;
            try {
                const res = await fetch(
                    `/order/payment-status/${encodeURIComponent(order.order_number)}`,
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    },
                );
                if (!res.ok || cancelled) return;

                const data = await res.json().catch(() => null);
                if (!data || cancelled) return;

                if (data.is_paid === true) {
                    setCurrentState('paid');
                    setMessage(
                        `Pembayaran QRIS untuk Pesanan #${order.order_number} terkonfirmasi LUNAS!`,
                    );
                    return;
                }

                if (
                    data.latest_payment?.status === 'expired' ||
                    data.latest_payment?.is_expired === true
                ) {
                    setCurrentState('expired');
                    setMessage('Batas waktu pembayaran QRIS telah berakhir.');
                } else if (data.latest_payment?.status === 'failed') {
                    setCurrentState('failed');
                    setMessage('Transaksi pembayaran QRIS dibatalkan.');
                }
            } catch {
                // Abaikan error jaringan sesaat
            }
        };

        const interval = setInterval(() => {
            if (attempts >= 12) {
                clearInterval(interval);
                return;
            }
            void poll();
        }, 2500);

        return () => {
            cancelled = true;
            clearInterval(interval);
        };
    }, [currentState, isEmbeddedChild, order]);

    // 5. Auto-redirect ke halaman status pesanan setelah konfirmasi LUNAS (khusus top-level tab)
    useEffect(() => {
        if (!order || currentState !== 'paid' || isEmbeddedChild) {
            return;
        }

        if (redirectSeconds <= 0) {
            router.visit(`/order/status/${order.order_number}`, {
                replace: true,
            });
            return;
        }

        const timer = setTimeout(() => {
            setRedirectSeconds((prev) => prev - 1);
        }, 1000);

        return () => clearTimeout(timer);
    }, [currentState, isEmbeddedChild, order, redirectSeconds]);

    const formatRupiah = (amount: number | string) => {
        const numeric =
            typeof amount === 'string' ? parseFloat(amount) : amount;
        const formatted = new Intl.NumberFormat('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 0,
        }).format(Number.isFinite(numeric) ? numeric : 0);

        return `Rp ${formatted}`;
    };

    const handleForceVerify = useCallback(async () => {
        if (!order || isChecking) return;
        setIsChecking(true);

        try {
            const response = await fetch(
                `/order/sync-payment/${encodeURIComponent(order.order_number)}`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: getCsrfHeaders(),
                },
            );
            const data = await response.json().catch(() => null);
            const msg =
                typeof data?.message === 'string' && data.message !== ''
                    ? data.message
                    : 'Status pembayaran telah diperiksa.';

            if (
                data?.status === 'paid' ||
                data?.status === 'already_paid' ||
                data?.payment_status === 'paid'
            ) {
                setCurrentState('paid');
                setMessage(msg);
                toast.success(msg);
            } else if (data?.status === 'expired') {
                setCurrentState('expired');
                setMessage(msg);
                toast.error(msg);
            } else if (data?.status === 'failed') {
                setCurrentState('failed');
                setMessage(msg);
                toast.error(msg);
            } else {
                setMessage(msg);
                toast.info(msg);
            }
        } catch {
            toast.error('Gagal memeriksa status pembayaran ke server.');
        } finally {
            setIsChecking(false);
        }
    }, [isChecking, order]);

    const handleRegenerateQris = () => {
        if (!order || isGeneratingQris) return;
        setIsGeneratingQris(true);

        router.post(
            `/order/switch-payment-method/${order.order_number}`,
            { payment_method: 'qris' },
            {
                onError: (errors) => {
                    const firstErr = Object.values(errors)[0];
                    toast.error(
                        typeof firstErr === 'string' && firstErr !== ''
                            ? firstErr
                            : 'Gagal membuat tagihan QRIS baru.',
                    );
                },
                onFinish: () => setIsGeneratingQris(false),
            },
        );
    };

    const handleSwitchToCash = () => {
        if (!order || isSwitchingCash) return;
        setIsSwitchingCash(true);

        router.post(
            `/order/switch-payment-method/${order.order_number}`,
            { payment_method: 'cash' },
            {
                onError: (errors) => {
                    const firstErr = Object.values(errors)[0];
                    toast.error(
                        typeof firstErr === 'string' && firstErr !== ''
                            ? firstErr
                            : 'Gagal mengalihkan ke Tunai di Kasir.',
                    );
                },
                onFinish: () => setIsSwitchingCash(false),
            },
        );
    };

    // Jika terbuka di dalam iframe In-App SideOrder, tampilkan layar transisi ringkas sementara parent mengambil alih
    if (isEmbeddedChild) {
        return (
            <>
                <Head title="Memproses Hasil Pembayaran • SIDE LINE" />
                <div className="flex min-h-screen flex-col items-center justify-center bg-[#FAF8F4] p-6 text-center font-sans">
                    <div className="space-y-3 rounded-2xl border border-[#E8E2D9] bg-[#FFFDFB] p-6 shadow-sm">
                        <div className="mx-auto size-10 animate-spin rounded-full border-3 border-[#F3EFE6] border-t-[#C52828]" />
                        <p className="text-sm font-bold text-[#1A1A1A]">
                            Menyinkronkan ke SideOrder...
                        </p>
                        {order && (
                            <a
                                href={
                                    currentState === 'paid'
                                        ? `/order/status/${order.order_number}`
                                        : `/order/pay/${order.order_number}`
                                }
                                target="_top"
                                className="inline-flex items-center justify-center rounded-lg bg-[#C52828] px-4 py-2 text-xs font-bold text-white"
                            >
                                Lanjutkan ke SideOrder
                            </a>
                        )}
                    </div>
                </div>
            </>
        );
    }

    const paymentSummary = order ? getOrderPaymentSummary(order) : null;
    const amountDue = order
        ? paymentSummary && paymentSummary.unpaidBalance > 0
            ? paymentSummary.unpaidBalance
            : parseFloat(order.total_amount) || 0
        : 0;
    const canResumePendingQris = Boolean(
        order &&
        paymentSession &&
        paymentSession.status === 'pending' &&
        !paymentSession.is_expired &&
        (paymentSession.embed_url ||
            paymentSession.checkout_url ||
            paymentSession.qr_string ||
            paymentSession.qr_image_url),
    );

    const pageTitle =
        currentState === 'paid'
            ? 'Pembayaran Berhasil • SIDE LINE'
            : currentState === 'pending_verification'
              ? 'Verifikasi Pembayaran • SIDE LINE'
              : 'Status Pembayaran • SIDE LINE';

    return (
        <>
            <Head title={pageTitle} />

            <div className="flex min-h-screen items-start justify-center bg-[#141413] font-sans selection:bg-[#C52828] selection:text-white md:py-6">
                <div className="relative flex min-h-screen w-full max-w-md flex-col overflow-x-hidden bg-[#FAF8F4] pb-10 shadow-2xl sm:max-w-lg md:min-h-[92vh] md:rounded-2xl md:border-[8px] md:border-[#242321]">
                    {/* Top Header */}
                    <header className="sticky top-0 z-20 flex items-center justify-between border-b border-[#EBE5DC] bg-[#FAF8F4]/95 px-4 py-3 backdrop-blur-xs">
                        {order ? (
                            <Link
                                href={`/order/status/${order.order_number}`}
                                className="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-[#E6DFD3] bg-[#F3EFE6] px-3 py-1.5 text-[11px] leading-none font-semibold text-[#1A1A1A] transition hover:bg-[#EAE3D5]"
                            >
                                <ArrowLeft weight="bold" className="size-3.5" />
                                <span>Status Pesanan</span>
                            </Link>
                        ) : (
                            <span className="text-xs font-extrabold tracking-wide text-[#1A1A1A]">
                                CAFÉ SIDE LINE
                            </span>
                        )}

                        {order && (
                            <span className="rounded-[4px] bg-[#1A1A1A] px-2.5 py-1.5 text-[10px] leading-none font-bold text-white">
                                MEJA {order.table.table_number}
                            </span>
                        )}
                    </header>

                    <main className="flex flex-1 flex-col justify-center p-4 sm:p-5">
                        {/* STATE: LUNAS BERHASIL */}
                        {currentState === 'paid' && order && (
                            <div className="space-y-5 rounded-2xl border border-emerald-200 bg-[#FFFDFB] p-6 text-center shadow-[0_4px_18px_rgba(16,185,129,0.08)]">
                                <div className="mx-auto flex size-16 items-center justify-center rounded-full bg-emerald-600 text-white shadow-md">
                                    <CheckCircle
                                        weight="fill"
                                        className="size-9"
                                    />
                                </div>

                                <div className="space-y-1.5">
                                    <span className="inline-block rounded-[4px] border border-emerald-200 bg-emerald-50 px-3 py-1 text-[11px] font-bold text-emerald-700">
                                        PEMBAYARAN LUNAS
                                    </span>
                                    <h1 className="text-lg font-extrabold text-[#1A1A1A]">
                                        Terima Kasih, {order.customer_name}!
                                    </h1>
                                    <p className="mx-auto max-w-xs text-xs leading-relaxed text-[#6E6A64]">
                                        {message ||
                                            'Pembayaran QRIS Anda telah terverifikasi. Pesanan Anda segera diracik oleh barista.'}
                                    </p>
                                </div>

                                <div className="space-y-2 rounded-xl border border-[#E8E2D9] bg-[#FAF8F4] p-4 text-left text-xs">
                                    <div className="flex items-center justify-between">
                                        <span className="text-[#6E6A64]">
                                            No. Pesanan
                                        </span>
                                        <span className="font-mono font-bold text-[#1A1A1A]">
                                            #{order.order_number}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-[#6E6A64]">
                                            Lokasi Meja
                                        </span>
                                        <span className="font-bold text-[#1A1A1A]">
                                            Meja {order.table.table_number}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-[#6E6A64]">
                                            Metode
                                        </span>
                                        <span className="font-bold text-emerald-700">
                                            QRIS •{' '}
                                            {paymentSession?.gateway_label ??
                                                paymentGateway?.label ??
                                                'Lunas'}
                                        </span>
                                    </div>
                                    {paymentSession?.gateway_reference_id && (
                                        <div className="flex items-center justify-between">
                                            <span className="text-[#6E6A64]">
                                                Ref. Transaksi
                                            </span>
                                            <span className="font-mono text-[11px] font-semibold text-[#3F3A34]">
                                                {
                                                    paymentSession.gateway_reference_id
                                                }
                                            </span>
                                        </div>
                                    )}
                                    <div className="flex items-center justify-between border-t border-dashed border-[#E6DFD3] pt-2 text-sm font-extrabold">
                                        <span>Total Dibayar</span>
                                        <span className="text-[#C52828] tabular-nums">
                                            {formatRupiah(order.total_amount)}
                                        </span>
                                    </div>
                                </div>

                                <div className="space-y-2">
                                    <Link
                                        href={`/order/status/${order.order_number}`}
                                        replace
                                        className="flex h-11 w-full items-center justify-center rounded-xl bg-[#C52828] text-xs font-bold text-white shadow-[0_6px_18px_rgba(197,40,40,0.28)] transition hover:bg-[#B02222]"
                                    >
                                        Pantau Progres Barista Sekarang
                                    </Link>
                                    <p className="text-[11px] text-[#8C857B] tabular-nums">
                                        Otomatis membuka status pesanan dalam{' '}
                                        <strong>{redirectSeconds} detik</strong>
                                        ...
                                    </p>
                                </div>
                            </div>
                        )}

                        {/* STATE: MENUNGGU VERIFIKASI (RETURN URL SEBELUM SETTLEMENT SELESAI) */}
                        {currentState === 'pending_verification' && order && (
                            <div className="space-y-5 rounded-2xl border border-[#F3D9B1] bg-[#FFFDFB] p-6 text-center shadow-xs">
                                <div className="mx-auto flex size-16 items-center justify-center rounded-full border border-[#F3D9B1] bg-[#FFF3E0] text-[#9A5B13]">
                                    <Clock
                                        weight="duotone"
                                        className="size-8"
                                    />
                                </div>

                                <div className="space-y-1.5">
                                    <span className="inline-flex items-center gap-1.5 rounded-[4px] border border-[#F3D9B1] bg-[#FFF3E0] px-3 py-1 text-[11px] font-bold text-[#9A5B13]">
                                        <ArrowsClockwise
                                            weight="bold"
                                            className="size-3.5 animate-spin"
                                        />
                                        <span>MEMVERIFIKASI PEMBAYARAN</span>
                                    </span>
                                    <h1 className="text-lg font-extrabold text-[#1A1A1A]">
                                        Menunggu Konfirmasi FCGateway
                                    </h1>
                                    <p className="mx-auto max-w-xs text-xs leading-relaxed text-[#6E6A64]">
                                        {message ||
                                            'Kami sedang memastikan pembayaran Anda di server FCGateway. Jika belum membayar, Anda dapat kembali ke layar QRIS di bawah.'}
                                    </p>
                                </div>

                                <div className="space-y-2">
                                    <button
                                        type="button"
                                        disabled={isChecking}
                                        onClick={() => void handleForceVerify()}
                                        className="flex h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-[#C52828] text-xs font-bold text-white shadow-sm transition hover:bg-[#B02222] disabled:opacity-60"
                                    >
                                        <ArrowsClockwise
                                            weight="bold"
                                            className={cn(
                                                'size-4',
                                                isChecking && 'animate-spin',
                                            )}
                                        />
                                        <span>
                                            {isChecking
                                                ? 'Memverifikasi...'
                                                : 'Cek Status Pembayaran Sekarang'}
                                        </span>
                                    </button>

                                    <Link
                                        href={`/order/pay/${order.order_number}`}
                                        className="flex h-10 w-full items-center justify-center gap-2 rounded-xl border border-[#E6DFD3] bg-[#F3EFE6] text-xs font-bold text-[#1A1A1A] transition hover:bg-[#EAE3D5]"
                                    >
                                        <QrCode
                                            weight="bold"
                                            className="size-4 text-[#C52828]"
                                        />
                                        <span>Kembali ke Layar QRIS</span>
                                    </Link>
                                </div>
                            </div>
                        )}

                        {/* STATE: DIBATALKAN / KEDALUWARSA / GAGAL */}
                        {(currentState === 'cancelled' ||
                            currentState === 'expired' ||
                            currentState === 'failed') &&
                            order && (
                                <div className="space-y-4 rounded-2xl border-[1.5px] border-[#C52828] bg-[#FFFDFB] p-6 text-center shadow-[0_4px_16px_rgba(197,40,40,0.06)]">
                                    <div className="mx-auto flex size-16 items-center justify-center rounded-full border border-[#F5C6C4] bg-[#FDECEB] text-[#C52828]">
                                        <WarningCircle
                                            weight="duotone"
                                            className="size-8"
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <span className="inline-block rounded-[4px] bg-[#FDECEB] px-3 py-0.5 text-[10.5px] font-bold text-[#C52828]">
                                            {currentState === 'expired'
                                                ? 'WAKTU QRIS HABIS'
                                                : currentState === 'failed'
                                                  ? 'PEMBAYARAN GAGAL'
                                                  : 'PEMBAYARAN DIBATALKAN'}
                                        </span>
                                        <h1 className="text-lg font-extrabold text-[#1A1A1A]">
                                            {currentState === 'expired'
                                                ? 'Sesi QRIS Kedaluwarsa'
                                                : 'Pembayaran Belum Selesai'}
                                        </h1>
                                        <p className="mx-auto max-w-xs text-xs leading-relaxed text-[#6E6A64]">
                                            {message ||
                                                `Tenang, pesanan #${order.order_number} masih tersimpan. Anda dapat melanjutkan pembayaran QRIS atau beralih ke tunai di kasir.`}
                                        </p>
                                    </div>

                                    <div className="space-y-1.5 rounded-xl border border-[#E8E2D9] bg-[#FAF8F4] p-3.5 text-left text-xs">
                                        <div className="flex items-center justify-between">
                                            <span className="text-[#6E6A64]">
                                                No. Pesanan
                                            </span>
                                            <span className="font-mono font-bold text-[#1A1A1A]">
                                                #{order.order_number}
                                            </span>
                                        </div>
                                        <div className="flex items-center justify-between">
                                            <span className="text-[#6E6A64]">
                                                Sisa Tagihan
                                            </span>
                                            <span className="font-extrabold text-[#C52828] tabular-nums">
                                                {formatRupiah(amountDue)}
                                            </span>
                                        </div>
                                    </div>

                                    <div className="space-y-2 pt-1">
                                        {canResumePendingQris ? (
                                            <Link
                                                href={`/order/pay/${order.order_number}`}
                                                className="flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-[#C52828] text-xs font-bold text-white shadow-[0_4px_14px_rgba(197,40,40,0.28)] transition hover:bg-[#B02222]"
                                            >
                                                <QrCode
                                                    weight="bold"
                                                    className="size-4"
                                                />
                                                <span>
                                                    Lanjutkan Pembayaran QRIS
                                                </span>
                                            </Link>
                                        ) : paymentPolicy.allow_digital &&
                                          order.order_status !== 'cancelled' ? (
                                            <button
                                                type="button"
                                                disabled={isGeneratingQris}
                                                onClick={handleRegenerateQris}
                                                className="flex h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-[#C52828] text-xs font-bold text-white shadow-[0_4px_14px_rgba(197,40,40,0.28)] transition hover:bg-[#B02222] disabled:opacity-50"
                                            >
                                                <QrCode
                                                    weight="bold"
                                                    className="size-4"
                                                />
                                                <span>
                                                    {isGeneratingQris
                                                        ? 'Menyiapkan QRIS Baru...'
                                                        : 'Buat Kode QRIS Baru'}
                                                </span>
                                            </button>
                                        ) : null}

                                        {paymentPolicy.allow_cash &&
                                            order.order_status !==
                                                'cancelled' && (
                                                <button
                                                    type="button"
                                                    disabled={isSwitchingCash}
                                                    onClick={handleSwitchToCash}
                                                    className="flex h-10 w-full cursor-pointer items-center justify-center gap-2 rounded-xl border border-[#E6DFD3] bg-[#F3EFE6] text-xs font-bold text-[#4A2C18] transition hover:bg-[#EAE3D5] disabled:opacity-50"
                                                >
                                                    <Money
                                                        weight="bold"
                                                        className="size-4"
                                                    />
                                                    <span>
                                                        {isSwitchingCash
                                                            ? 'Mengalihkan...'
                                                            : 'Alihkan ke Tunai di Kasir'}
                                                    </span>
                                                </button>
                                            )}

                                        {order.order_status !== 'cancelled' && (
                                            <button
                                                type="button"
                                                disabled={isChecking}
                                                onClick={() =>
                                                    void handleForceVerify()
                                                }
                                                className="flex h-9 w-full cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50/80 text-[11.5px] font-bold text-emerald-800 transition hover:bg-emerald-100 disabled:opacity-60"
                                            >
                                                <ArrowsClockwise
                                                    weight="bold"
                                                    className={cn(
                                                        'size-3.5 text-emerald-700',
                                                        isChecking &&
                                                            'animate-spin',
                                                    )}
                                                />
                                                <span>
                                                    {isChecking
                                                        ? 'Memverifikasi...'
                                                        : 'Sudah Terlanjur Bayar? Cek Status'}
                                                </span>
                                            </button>
                                        )}

                                        <Link
                                            href={`/order/status/${order.order_number}`}
                                            className="inline-flex items-center justify-center gap-1.5 pt-1 text-xs font-semibold text-[#6E6A64] transition hover:text-[#1A1A1A]"
                                        >
                                            <Receipt
                                                weight="duotone"
                                                className="size-4"
                                            />
                                            <span>
                                                Lihat Halaman Status &amp; Nota
                                            </span>
                                        </Link>
                                    </div>
                                </div>
                            )}

                        {/* STATE: PESANAN TIDAK DITEMUKAN */}
                        {currentState === 'not_found' && (
                            <div className="space-y-4 rounded-2xl border border-[#E8E2D9] bg-[#FFFDFB] p-6 text-center shadow-xs">
                                <div className="mx-auto flex size-14 items-center justify-center rounded-full border border-[#E6DFD3] bg-[#F3EFE6] text-[#4A2C18]">
                                    <Receipt
                                        weight="duotone"
                                        className="size-7"
                                    />
                                </div>
                                <div className="space-y-1">
                                    <h1 className="text-base font-extrabold text-[#1A1A1A]">
                                        Sesi Pembayaran Tidak Ditemukan
                                    </h1>
                                    <p className="mx-auto max-w-xs text-xs leading-relaxed text-[#6E6A64]">
                                        {message ||
                                            'Tautan kembali pembayaran ini tidak memuat nomor pesanan aktif. Silakan pindai ulang QR pada meja Anda atau tanyakan status pesanan ke kasir.'}
                                    </p>
                                </div>
                                <Link
                                    href="/"
                                    className="inline-flex h-10 items-center justify-center rounded-xl bg-[#C52828] px-5 text-xs font-bold text-white transition hover:bg-[#B02222]"
                                >
                                    Kembali ke Beranda SideOrder
                                </Link>
                            </div>
                        )}
                    </main>
                </div>
            </div>
        </>
    );
}
