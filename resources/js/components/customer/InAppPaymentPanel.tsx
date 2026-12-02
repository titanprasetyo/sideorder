import {
    ArrowClockwise,
    ArrowSquareOut,
    Clock,
    DownloadSimple,
    QrCode,
    ShieldCheck,
    WarningCircle,
} from '@phosphor-icons/react';
import QRCode from 'qrcode';
import { useEffect, useState, type ReactNode } from 'react';
import { toast } from 'sonner';

import { downloadDataUrlSafely } from '@/lib/safe-download';
import { cn } from '@/lib/utils';

export const PAYMENT_RESULT_MESSAGE_TYPE = 'SIDEORDER_PAYMENT_RESULT';
export const LAST_PAYMENT_ORDER_STORAGE_KEY = 'sideorder_last_payment_order';

export interface CustomerPaymentSession {
    payment_reference: string;
    gateway: string;
    gateway_label: string;
    method: string;
    channel: string;
    type: string;
    amount: number;
    fee_amount: number;
    status: string;
    is_expired: boolean;
    gateway_reference_id: string | null;
    short_code: string | null;
    checkout_url: string | null;
    embed_url: string | null;
    external_url?: string | null;
    qr_string: string | null;
    qr_image_url: string | null;
    expired_at: string | null;
    paid_at: string | null;
}

interface InAppPaymentPanelProps {
    orderNumber: string;
    amountDue: number;
    session: CustomerPaymentSession;
    formatRupiah: (amount: number | string) => string;
    remainingSeconds?: number | null;
}

const SUPPORTED_WALLETS = ['GoPay', 'DANA', 'OVO', 'ShopeePay', 'm-Banking'];

export default function InAppPaymentPanel({
    orderNumber,
    amountDue,
    session,
    formatRupiah,
    remainingSeconds = null,
}: InAppPaymentPanelProps) {
    const [qrDataUrl, setQrDataUrl] = useState<string | null>(null);
    const [qrRenderError, setQrRenderError] = useState(false);
    const [imageLoadError, setImageLoadError] = useState(false);
    const [iframeLoaded, setIframeLoaded] = useState(false);
    const [iframeSlowWarning, setIframeSlowWarning] = useState(false);
    const [iframeKey, setIframeKey] = useState(0);
    const [isDownloadingQr, setIsDownloadingQr] = useState(false);

    const hasNativeQrString = Boolean(session.qr_string && !qrRenderError);
    const hasDirectQrImage = Boolean(
        !hasNativeQrString && session.qr_image_url && !imageLoadError,
    );
    const embedSrc = session.embed_url;
    const externalFallbackUrl =
        session.external_url || session.embed_url || session.checkout_url;

    // Render QRIS string (EMVCo) ke PNG Data URL beresolusi tajam bila FCGateway mengirim qr_string/dynamic_qris
    useEffect(() => {
        if (!session.qr_string) {
            setQrDataUrl(null);
            setQrRenderError(false);
            return;
        }

        let cancelled = false;
        setQrRenderError(false);

        QRCode.toDataURL(session.qr_string, {
            width: 512,
            margin: 2,
            errorCorrectionLevel: 'M',
            color: {
                dark: '#1A1A1A',
                light: '#FFFFFF',
            },
        })
            .then((url) => {
                if (!cancelled) {
                    setQrDataUrl(url);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setQrRenderError(true);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [session.qr_string]);

    // Reset state loader saat URL embed berubah atau user klik muat ulang frame
    useEffect(() => {
        setIframeLoaded(false);
        setIframeSlowWarning(false);

        if (hasNativeQrString || hasDirectQrImage || !embedSrc) {
            return;
        }

        const slowTimer = setTimeout(() => {
            setIframeSlowWarning(true);
        }, 6500);

        return () => clearTimeout(slowTimer);
    }, [embedSrc, hasDirectQrImage, hasNativeQrString, iframeKey]);

    const handleDownloadQr = async () => {
        if (!qrDataUrl || isDownloadingQr) {
            return;
        }

        setIsDownloadingQr(true);
        try {
            await downloadDataUrlSafely(
                qrDataUrl,
                `QRIS-SIDELINE-${orderNumber}.png`,
            );
            toast.success(
                'Gambar QRIS berhasil disimpan! Anda dapat mengunggahnya di aplikasi e-wallet/m-Banking.',
            );
        } catch {
            toast.error(
                'Gagal menyimpan gambar QRIS. Silakan screenshot layar.',
            );
        } finally {
            setIsDownloadingQr(false);
        }
    };

    const handleReloadFrame = () => {
        setIframeKey((prev) => prev + 1);
    };

    const activeMode: 'native' | 'image' | 'embedded' | 'unavailable' =
        hasNativeQrString
            ? 'native'
            : hasDirectQrImage
              ? 'image'
              : embedSrc
                ? 'embedded'
                : 'unavailable';

    const countdownText =
        remainingSeconds === null || remainingSeconds === undefined
            ? null
            : remainingSeconds > 0
              ? `${String(Math.floor(remainingSeconds / 60)).padStart(2, '0')}:${String(remainingSeconds % 60).padStart(2, '0')}`
              : 'Habis';
    const isCountdownUrgent =
        typeof remainingSeconds === 'number' && remainingSeconds <= 120;

    const renderQrFrame = (imageNode: ReactNode) => (
        <div className="mx-auto w-full max-w-[280px]">
            <div className="relative rounded-2xl border-2 border-[#1A1A1A] bg-white p-3 shadow-[0_8px_24px_rgba(26,26,26,0.08)]">
                <div className="aspect-square w-full overflow-hidden rounded-lg bg-white">
                    {imageNode}
                </div>
                <div className="mt-3 flex items-center justify-center gap-1.5 border-t border-dashed border-[#E6DFD3] pt-2.5 text-[11px] font-bold tracking-wide text-[#4A2C18] uppercase">
                    <QrCode weight="bold" className="size-3.5 text-[#C52828]" />
                    <span>QRIS • Café Side Line</span>
                </div>
            </div>
        </div>
    );

    const howToSteps = [
        'Buka aplikasi e-wallet atau m-Banking.',
        'Pilih menu Scan / Bayar, lalu arahkan ke kode QR.',
        'Pastikan nominal sesuai, lalu konfirmasi pembayaran.',
    ];

    return (
        <div className="overflow-hidden rounded-2xl border border-[#E8E2D9] bg-[#FFFDFB] shadow-[0_6px_22px_rgba(26,26,26,0.06)]">
            {/* Header */}
            <div className="flex items-center justify-between gap-3 border-b border-[#EBE5DC] bg-[#F7F4EE] px-4 py-3">
                <div className="flex min-w-0 items-center gap-2.5">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-[#C52828] text-white">
                        <QrCode weight="bold" className="size-5" />
                    </div>
                    <div className="min-w-0">
                        <h2 className="text-[14px] leading-tight font-extrabold text-[#1A1A1A]">
                            {activeMode === 'embedded'
                                ? 'Bayar dengan QRIS'
                                : 'Scan QRIS untuk Bayar'}
                        </h2>
                        <p className="mt-0.5 text-[11.5px] leading-snug text-[#6E6A64]">
                            Semua e-wallet & m-Banking didukung
                        </p>
                    </div>
                </div>
                <span className="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[10.5px] font-bold text-emerald-700">
                    <span className="size-1.5 animate-pulse rounded-full bg-emerald-500" />
                    Live
                </span>
            </div>

            {/* Nominal & Countdown */}
            <div className="flex flex-wrap items-end justify-between gap-x-3 gap-y-2 px-4 pt-4">
                <div className="min-w-0">
                    <span className="block text-[11.5px] font-semibold text-[#7C756B]">
                        Total yang harus dibayar
                    </span>
                    <span className="block text-[26px] leading-tight font-black text-[#C52828] tabular-nums">
                        {formatRupiah(amountDue)}
                    </span>
                </div>
                {countdownText && (
                    <div
                        className={cn(
                            'inline-flex shrink-0 items-center gap-1.5 rounded-xl border px-2.5 py-1.5',
                            isCountdownUrgent
                                ? 'border-[#F5C6C4] bg-[#FDECEB] text-[#C52828]'
                                : 'border-[#F3D9B1] bg-[#FFF3E0] text-[#9A5B13]',
                        )}
                    >
                        <Clock weight="bold" className="size-4" />
                        <div className="leading-none">
                            <span className="block text-[9.5px] font-semibold uppercase">
                                Berlaku
                            </span>
                            <span className="mt-0.5 block text-[14px] font-extrabold tabular-nums">
                                {countdownText}
                            </span>
                        </div>
                    </div>
                )}
            </div>

            {/* MODE 1 & 2: KODE QR (NATIVE / IMAGE) */}
            {(activeMode === 'native' || activeMode === 'image') && (
                <div className="space-y-4 p-4">
                    {activeMode === 'native'
                        ? renderQrFrame(
                              qrDataUrl ? (
                                  <img
                                      src={qrDataUrl}
                                      alt={`Kode QRIS Pesanan ${orderNumber}`}
                                      className="block size-full object-contain"
                                  />
                              ) : (
                                  <div className="flex size-full flex-col items-center justify-center gap-2 bg-[#FAF8F4] text-[12px] font-semibold text-[#8C857B]">
                                      <span className="size-7 animate-spin rounded-full border-[3px] border-[#EFE9DF] border-t-[#C52828]" />
                                      Menyiapkan kode QRIS...
                                  </div>
                              ),
                          )
                        : session.qr_image_url &&
                          renderQrFrame(
                              <img
                                  src={session.qr_image_url}
                                  alt={`Kode QRIS Pesanan ${orderNumber}`}
                                  onError={() => setImageLoadError(true)}
                                  className="block size-full object-contain"
                              />,
                          )}

                    {activeMode === 'native' && qrDataUrl && (
                        <button
                            type="button"
                            disabled={isDownloadingQr}
                            onClick={() => void handleDownloadQr()}
                            className="mx-auto flex h-11 w-full max-w-[280px] cursor-pointer items-center justify-center gap-2 rounded-xl border border-[#E6DFD3] bg-white px-4 text-[13px] font-bold text-[#1A1A1A] transition hover:bg-[#F3EFE6] active:scale-[0.99] disabled:opacity-60"
                        >
                            <DownloadSimple
                                weight="bold"
                                className="size-4 shrink-0 text-[#C52828]"
                            />
                            <span>
                                {isDownloadingQr
                                    ? 'Menyimpan...'
                                    : 'Simpan QRIS ke Galeri'}
                            </span>
                        </button>
                    )}

                    {/* Cara Bayar */}
                    <div className="rounded-xl border border-[#EBE5DC] bg-[#FAF8F4] p-3.5">
                        <p className="mb-2.5 text-[12.5px] font-bold text-[#1A1A1A]">
                            Cara bayar
                        </p>
                        <ol className="space-y-2">
                            {howToSteps.map((step, index) => (
                                <li
                                    key={step}
                                    className="flex items-start gap-2.5 text-[12px] leading-snug text-[#3F3A34]"
                                >
                                    <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-[#1A1A1A] text-[10.5px] font-bold text-white">
                                        {index + 1}
                                    </span>
                                    <span className="pt-0.5">{step}</span>
                                </li>
                            ))}
                        </ol>
                        <div className="mt-3 flex flex-wrap gap-1.5 border-t border-[#EBE5DC] pt-3">
                            {SUPPORTED_WALLETS.map((wallet) => (
                                <span
                                    key={wallet}
                                    className="rounded-md border border-[#E8E2D9] bg-white px-2 py-1 text-[10.5px] font-semibold text-[#5E5850]"
                                >
                                    {wallet}
                                </span>
                            ))}
                        </div>
                    </div>

                    <p className="flex items-start justify-center gap-1.5 text-center text-[11.5px] leading-snug text-[#6E6A64]">
                        <ShieldCheck
                            weight="fill"
                            className="mt-px size-4 shrink-0 text-emerald-600"
                        />
                        <span>
                            Halaman ini otomatis berubah saat pembayaran lunas.
                        </span>
                    </p>
                </div>
            )}

            {/* MODE 3: EMBEDDED IN-APP CHECKOUT FRAME */}
            {activeMode === 'embedded' && embedSrc && (
                <div className="space-y-3 p-3 sm:p-4">
                    <div className="relative overflow-hidden rounded-xl border border-[#E4DDD1] bg-white">
                        {!iframeLoaded && (
                            <div className="absolute inset-0 z-10 flex flex-col items-center justify-center gap-3 bg-[#FFFDFB] p-6 text-center">
                                <div className="size-9 animate-spin rounded-full border-[3px] border-[#F3EFE6] border-t-[#C52828]" />
                                <div className="space-y-1">
                                    <p className="text-[13px] font-bold text-[#1A1A1A]">
                                        Memuat kode QRIS...
                                    </p>
                                    <p className="text-[12px] break-words text-[#6E6A64]">
                                        Pesanan #{orderNumber}
                                    </p>
                                </div>
                                {iframeSlowWarning && externalFallbackUrl && (
                                    <div className="mt-1 w-full max-w-[300px] space-y-2.5 rounded-xl border border-amber-200 bg-amber-50 p-3 text-left text-[12px] text-amber-950">
                                        <p className="font-semibold">
                                            Panel butuh waktu lebih lama atau
                                            dibatasi browser Anda.
                                        </p>
                                        <div className="grid grid-cols-2 gap-2">
                                            <button
                                                type="button"
                                                onClick={handleReloadFrame}
                                                className="inline-flex h-9 cursor-pointer items-center justify-center gap-1 rounded-lg border border-amber-300 bg-white px-2 text-[12px] font-bold text-amber-900 hover:bg-amber-100"
                                            >
                                                <ArrowClockwise
                                                    weight="bold"
                                                    className="size-3.5 shrink-0"
                                                />
                                                Muat Ulang
                                            </button>
                                            <a
                                                href={externalFallbackUrl}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-flex h-9 items-center justify-center gap-1 rounded-lg bg-[#C52828] px-2 text-[12px] font-bold text-white hover:bg-[#B02222]"
                                            >
                                                <ArrowSquareOut
                                                    weight="bold"
                                                    className="size-3.5 shrink-0"
                                                />
                                                Buka Penuh
                                            </a>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}

                        <iframe
                            key={iframeKey}
                            src={embedSrc}
                            title={`Pembayaran QRIS SideOrder ${orderNumber}`}
                            onLoad={() => {
                                setIframeLoaded(true);
                                setIframeSlowWarning(false);
                            }}
                            allow="payment; clipboard-write"
                            className={cn(
                                'block h-[max(520px,72dvh)] max-h-[720px] w-full border-0 bg-white transition-opacity duration-300',
                                iframeLoaded ? 'opacity-100' : 'opacity-0',
                            )}
                        />
                    </div>

                    <div className="grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            onClick={handleReloadFrame}
                            className="inline-flex h-10 cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-[#E6DFD3] bg-white px-3 text-[12.5px] font-bold text-[#4A2C18] transition hover:bg-[#F3EFE6]"
                        >
                            <ArrowClockwise
                                weight="bold"
                                className="size-4 shrink-0"
                            />
                            <span>Muat Ulang</span>
                        </button>
                        {externalFallbackUrl ? (
                            <a
                                href={externalFallbackUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex h-10 items-center justify-center gap-1.5 rounded-xl border border-[#C52828]/30 bg-[#FFF8F7] px-3 text-[12.5px] font-bold text-[#C52828] transition hover:bg-[#FDECEB]"
                            >
                                <ArrowSquareOut
                                    weight="bold"
                                    className="size-4 shrink-0"
                                />
                                <span>Layar Penuh</span>
                            </a>
                        ) : (
                            <span />
                        )}
                    </div>

                    <p className="flex items-start justify-center gap-1.5 text-center text-[11.5px] leading-snug text-[#6E6A64]">
                        <ShieldCheck
                            weight="fill"
                            className="mt-px size-4 shrink-0 text-emerald-600"
                        />
                        <span>
                            Terenkripsi • Status lunas terdeteksi otomatis
                        </span>
                    </p>
                </div>
            )}

            {/* MODE 4: UNAVAILABLE */}
            {activeMode === 'unavailable' && (
                <div className="space-y-2 p-6 text-center">
                    <div className="mx-auto flex size-12 items-center justify-center rounded-full bg-[#FDECEB] text-[#C52828]">
                        <WarningCircle weight="duotone" className="size-6" />
                    </div>
                    <p className="text-[13px] font-bold text-[#1A1A1A]">
                        Kode QRIS belum tersedia
                    </p>
                    <p className="text-[12px] leading-relaxed text-[#6E6A64]">
                        Tekan "Cek Status" di bawah, atau beralih ke pembayaran
                        tunai di kasir.
                    </p>
                </div>
            )}
        </div>
    );
}
