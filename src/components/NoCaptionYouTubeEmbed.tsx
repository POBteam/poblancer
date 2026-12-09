'use client';

import {useCallback, useEffect, useId, useRef, useState} from 'react';

type NoCaptionYouTubeEmbedProps = {
  videoId: string;
  title: string;
  autoplay?: boolean;
  loading?: 'eager' | 'lazy';
};

const YOUTUBE_ORIGINS = new Set(['https://www.youtube-nocookie.com', 'https://www.youtube.com']);

function disableCaptions(iframe: HTMLIFrameElement | null, playerId: string) {
  const win = iframe?.contentWindow;
  if (!win) return;
  try {
    win.postMessage(JSON.stringify({event: 'listening', id: playerId, channel: 'widget'}), '*');
    for (const cmd of [
      {event: 'command', func: 'setOption', args: ['captions', 'track', {}]},
      {event: 'command', func: 'unloadModule', args: ['captions']},
      {event: 'command', func: 'unloadModule', args: ['cc']},
    ]) {
      win.postMessage(JSON.stringify(cmd), '*');
    }
  } catch {
    // Ignore cross-origin postMessage failures before the player frame is ready.
  }
}

/**
 * Renders a privacy-enhanced YouTube embed and uses the YouTube IFrame Player API
 * (`enablejsapi=1` + `unloadModule`) to keep closed captions turned off on both
 * the freelancer and employer signup players.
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

  useEffect(() => {
    setOrigin(window.location.origin);
  }, []);

  const syncDisable = useCallback(() => {
    disableCaptions(iframeRef.current, playerId);
  }, [playerId]);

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
      } catch {
        // Ignore non-JSON player messages.
      }
    }

    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [syncDisable]);

  const params = new URLSearchParams({
    rel: '0',
    playsinline: '1',
    controls: '0',
    iv_load_policy: '3',
    cc_load_policy: '0',
    enablejsapi: '1',
  });
  if (autoplay) params.set('autoplay', '1');
  if (origin) params.set('origin', origin);

  return (
    <iframe
      ref={iframeRef}
      title={title}
      src={`https://www.youtube-nocookie.com/embed/${videoId}?${params.toString()}`}
      loading={loading}
      allow={autoplay ? 'autoplay; encrypted-media; picture-in-picture' : 'encrypted-media; picture-in-picture; fullscreen'}
      allowFullScreen
      referrerPolicy="strict-origin-when-cross-origin"
      onLoad={syncDisable}
    />
  );
}
