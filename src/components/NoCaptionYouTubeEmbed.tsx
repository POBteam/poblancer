'use client';

import './signup-fullscreen.css';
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
    sendCommand(iframe, 'setOption', ['captions', 'reload', true]);
    sendCommand(iframe, 'unloadModule', ['captions']);
    sendCommand(iframe, 'unloadModule', ['cc']);
  } catch {
    // Ignore cross-origin postMessage failures before the player frame is ready.
  }
}

/**
 * Renders a privacy-enhanced YouTube embed using the official IFrame Player API
 * (`enablejsapi=1`) to keep closed captions turned off and prevent hover/paused/ended
 * YouTube "More videos" overlays with an on-site player shield and resume cover.
 */
export default function NoCaptionYouTubeEmbed({
  videoId,
  title,
  autoplay = false,
  loading,
}: NoCaptionYouTubeEmbedProps) {
  const iframeRef = useRef<HTMLIFrameElement>(null);
  const wrapper = useRef<HTMLDivElement>(null);
  const [fullscreen, setFullscreen] = useState(false);
  const [fullscreenError, setFullscreenError] = useState('');
  useEffect(() => {
    const sync = () => setFullscreen(document.fullscreenElement === wrapper.current);
    document.addEventListener('fullscreenchange', sync);
    return () => document.removeEventListener('fullscreenchange', sync);
  }, []);
  async function toggleFullscreen() {
    try {
      setFullscreenError('');
      if (document.fullscreenElement === wrapper.current) await document.exitFullscreen();
      else await wrapper.current!.requestFullscreen();
    } catch {
      setFullscreenError('Fullscreen is unavailable in this browser.');
    }
  }
  const playerId = useId();
  const [origin, setOrigin] = useState('');
  const [playerState, setPlayerState] = useState<number | null>(null);
  const [muted, setMuted] = useState(false);

  useEffect(() => {
    setOrigin(window.location.origin);
  }, []);

  const syncDisable = useCallback(() => {
    disableCaptions(iframeRef.current, playerId);
  }, [playerId]);

  useEffect(() => {
    if (!origin) return;
    const t1 = setTimeout(syncDisable, 350);
    const t2 = setTimeout(syncDisable, 900);
    return () => {
      clearTimeout(t1);
      clearTimeout(t2);
    };
  }, [origin, syncDisable]);

  useEffect(() => {
    if (playerState !== 1 && playerState !== 3) return;
    syncDisable();
    const timers = [100, 350, 800, 1600].map((ms) => setTimeout(syncDisable, ms));
    return () => timers.forEach(clearTimeout);
  }, [playerState, syncDisable]);

  useEffect(() => {
    function onMessage(event: MessageEvent) {
      if (!YOUTUBE_ORIGINS.has(event.origin)) return;
      if (event.source !== iframeRef.current?.contentWindow) return;
      if (typeof event.data !== 'string') return;
      try {
        const payload = JSON.parse(event.data);
        const evt = payload?.event;
        const hasCaptionTrack = Boolean(payload?.info?.captions?.track?.languageCode);
        if (
          evt === 'onReady' ||
          evt === 'onApiChange' ||
          evt === 'onStateChange' ||
          evt === 'initialDelivery' ||
          evt === 'apiInfoDelivery' ||
          hasCaptionTrack
        ) {
          syncDisable();
        }
        if (evt === 'onStateChange' && typeof payload?.info === 'number') {
          setPlayerState(payload.info);
        } else if (typeof payload?.info?.playerState === 'number') {
          setPlayerState(payload.info.playerState);
        }
        if (typeof payload?.info?.muted === 'boolean') {
          setMuted(payload.info.muted);
        }
      } catch {
        // Ignore non-JSON player messages.
      }
    }

    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [syncDisable]);

  const handlePlay = () => {
    if (playerState === 0) {
      sendCommand(iframeRef.current, 'seekTo', [0, true]);
    }
    sendCommand(iframeRef.current, 'playVideo');
    syncDisable();
    setPlayerState(3);
  };

  const handlePause = () => {
    sendCommand(iframeRef.current, 'pauseVideo');
    setPlayerState(2);
  };

  const handleToggleMute = () => {
    if (muted) {
      sendCommand(iframeRef.current, 'unMute');
      setMuted(false);
    } else {
      sendCommand(iframeRef.current, 'mute');
      setMuted(true);
    }
  };

  const handleRestart = () => {
    sendCommand(iframeRef.current, 'seekTo', [0, true]);
    sendCommand(iframeRef.current, 'playVideo');
    syncDisable();
  };

  const params = new URLSearchParams({
    rel: '0',
    playsinline: '1',
    controls: '0',
    iv_load_policy: '3',
    fs: '1',
    disablekb: '1',
    loop: '0',
    cc_load_policy: '0',
    enablejsapi: '1',
  });
  if (autoplay) params.set('autoplay', '1');
  if (origin) params.set('origin', origin);

  const isPausedOrEnded = playerState === 2 || playerState === 0;
  const isPlaying = playerState === 1 || playerState === 3;
  const showPauseCover = isPausedOrEnded;

  return (
    <div ref={wrapper} className={isPlaying ? 'pob-signup-yt-wrap is-playing' : 'pob-signup-yt-wrap'}>
      {origin ? (
        <iframe
          ref={iframeRef}
          title={title}
          src={`https://www.youtube-nocookie.com/embed/${videoId}?${params.toString()}`}
          loading={loading}
          allow={autoplay ? 'autoplay; encrypted-media; picture-in-picture' : 'encrypted-media; picture-in-picture'}
          referrerPolicy="strict-origin-when-cross-origin"
          allowFullScreen
          tabIndex={-1}
          onLoad={syncDisable}
        />
      ) : (
        <div style={{width: '100%', aspectRatio: '16 / 9', background: '#07062b'}} aria-hidden="true" />
      )}
      {isPlaying && (
        <div className="pob-signup-yt-shield">
          <button
            type="button"
            className="pob-signup-yt-stage"
            onClick={handlePause}
            aria-label={`Pause ${title}`}
          />
          <div className="pob-signup-yt-bar">
            <button type="button" className="pob-signup-yt-ctrl" onClick={handlePause}>
              Pause
            </button>
            <button type="button" className="pob-signup-yt-ctrl" onClick={handleToggleMute}>
              {muted ? 'Unmute' : 'Mute'}
            </button>
            <button type="button" className="pob-signup-yt-ctrl" onClick={handleRestart}>
              Restart
            </button>
          </div>
        </div>
      )}
      {showPauseCover && (
        <button
          type="button"
          className="pob-signup-yt-cover"
          onClick={handlePlay}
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
      <button type="button" className="pob-signup-yt-ctrl pob-video-fullscreen" onClick={toggleFullscreen} aria-pressed={fullscreen}>
        {fullscreen ? 'Exit full screen' : 'Full screen'}
      </button>
      {fullscreenError && <span className="pob-video-fullscreen-error" role="status">{fullscreenError}</span>}
    </div>
  );
}
