'use client';

import {useCallback, useEffect, useId, useRef, useState} from 'react';

type NoCaptionYouTubeEmbedProps = {
  videoId: string;
  title: string;
  autoplay?: boolean;
  loading?: 'eager' | 'lazy';
};

const YOUTUBE_ORIGINS = new Set(['https://www.youtube-nocookie.com', 'https://www.youtube.com']);

function sendCommand(iframe: HTMLIFrameElement | null, func: string, args: unknown[] = []) {
  const win = iframe?.contentWindow;
  if (!win) return;
  try {
    win.postMessage(JSON.stringify({event: 'command', func, args}), '*');
  } catch {
    // Ignore cross-origin postMessage errors before the frame is ready.
  }
}

function disableCaptions(iframe: HTMLIFrameElement | null, playerId: string) {
  const win = iframe?.contentWindow;
  if (!win) return;
  try {
    win.postMessage(JSON.stringify({event: 'listening', id: playerId, channel: 'widget'}), '*');
    sendCommand(iframe, 'setOption', ['captions', 'track', {}]);
    sendCommand(iframe, 'unloadModule', ['captions']);
    sendCommand(iframe, 'unloadModule', ['cc']);
  } catch {
    // Ignore cross-origin postMessage failures before the player frame is ready.
  }
}

/**
 * Renders a privacy-enhanced YouTube embed using the official IFrame Player API
 * (`enablejsapi=1`) to keep closed captions turned off and cover YouTube's
 * paused/ended "More videos" shelf with an on-site resume overlay.
 */
export default function NoCaptionYouTubeEmbed({
  videoId,
  title,
  autoplay = false,
  loading,
}: NoCaptionYouTubeEmbedProps) {
  const iframeRef = useRef<HTMLIFrameElement>(null);
  const playerId = useId();
  const [origin, setOrigin] = useState('');
  const [playerState, setPlayerState] = useState<number | null>(null);

  useEffect(() => {
    setOrigin(window.location.origin);
  }, []);

  const syncDisable = useCallback(() => {
    disableCaptions(iframeRef.current, playerId);
  }, [playerId]);

  useEffect(() => {
    if (!origin) return;
    const t = setTimeout(syncDisable, 600);
    return () => clearTimeout(t);
  }, [origin, syncDisable]);

  useEffect(() => {
    function onMessage(event: MessageEvent) {
      if (!YOUTUBE_ORIGINS.has(event.origin)) return;
      if (event.source !== iframeRef.current?.contentWindow) return;
      if (typeof event.data !== 'string') return;
      try {
        const payload = JSON.parse(event.data);
        const evt = payload?.event;
        if (evt === 'onReady' || evt === 'onApiChange' || evt === 'onStateChange' || evt === 'initialDelivery') {
          syncDisable();
        }
        if (typeof payload?.info?.playerState === 'number') {
          setPlayerState(payload.info.playerState);
        }
      } catch {
        // Ignore non-JSON player messages.
      }
    }

    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [syncDisable]);

  const handleResume = () => {
    if (playerState === 0) {
      sendCommand(iframeRef.current, 'seekTo', [0, true]);
    }
    sendCommand(iframeRef.current, 'playVideo');
    syncDisable();
    setPlayerState(3);
  };

  const params = new URLSearchParams({
    rel: '0',
    playsinline: '1',
    controls: '0',
    iv_load_policy: '3',
    fs: '0',
    disablekb: '1',
    loop: '1',
    playlist: videoId,
    cc_load_policy: '0',
    enablejsapi: '1',
  });
  if (autoplay) params.set('autoplay', '1');
  if (origin) params.set('origin', origin);

  const showPauseCover = playerState === 2 || playerState === 0;

  return (
    <div className="pob-signup-yt-wrap">
      {origin ? (
        <iframe
          ref={iframeRef}
          title={title}
          src={`https://www.youtube-nocookie.com/embed/${videoId}?${params.toString()}`}
          loading={loading}
          allow={autoplay ? 'autoplay; encrypted-media; picture-in-picture' : 'encrypted-media; picture-in-picture'}
          referrerPolicy="strict-origin-when-cross-origin"
          onLoad={syncDisable}
        />
      ) : (
        <div style={{width: '100%', aspectRatio: '16 / 9', background: '#07062b'}} aria-hidden="true" />
      )}
      {showPauseCover && (
        <button
          type="button"
          className="pob-signup-yt-cover"
          onClick={handleResume}
          aria-label={playerState === 0 ? `Replay ${title}` : `Resume ${title}`}
        >
          <img
            src={`https://i.ytimg.com/vi/${videoId}/hqdefault.jpg`}
            alt=""
            className="pob-signup-yt-poster"
          />
          <span className="pob-signup-yt-scrim" aria-hidden="true" />
          <span className="pob-signup-yt-cta">
            <span className="pob-signup-yt-play" aria-hidden="true">{playerState === 0 ? '↺' : '▶'}</span>
            <span>{playerState === 0 ? 'Watch again' : 'Resume video'}</span>
          </span>
        </button>
      )}
    </div>
  );
}
