// SIS Play player for the Moodle App.
//
// Evaluated by the app in the component context (ngOnInit): `this` is the component instance, every property set on
// `this` is visible to the template, and services are injected by class name (this.CoreSitesProvider).
// YouTube and Vimeo are created by their SDKs inside divs of the template (core-iframe rewrites their URLs and breaks
// both players). Progress is sent as batches of watched segments, exactly like the web client.

var that = this;
var SEND_INTERVAL = 10000;
var MAX_SEGMENTS = 50;
var MERGE_GAP = 1000;
var MIN_SEGMENT = 250;
var MAX_GAP = 2000;
var END_MARGIN = 2000;
var YT_API_URL = 'https://www.youtube.com/iframe_api';

var other = this.CONTENT_OTHERDATA || {};
var options = null;
// The app may hand the JSON string over as is or already parsed, depending on its version.
if (other.options && typeof other.options === 'object') {
    options = other.options;
} else {
    try {
        options = JSON.parse(other.options || 'null');
    } catch (e) {
        console.warn('[sisplay] options could not be parsed', e);
        options = null;
    }
}
var cmid = options ? options.cmid : 0;
// Diagnostic messages come from the server already translated; the key is the fallback.
var strings = (options && options.strings) || {};

function text(key) {
    return strings[key] || key;
}

this.loading = true;
this.error = false;
this.options = null;
this.showmedia = false;
this.showyoutube = false;
this.showvimeo = false;
this.showembed = false;
this.showmap = false;
this.segments = [];

var intervals = [];
var durationms = 0;
var maxWatched = 0;
var pending = [];
var inflight = null;
var lastms = null;
var playing = false;
var position = 0;
var timer = null;
var destroyed = false;
var adapter = null;
var cleanups = [];

function refresh() {
    try {
        that.ChangeDetectorRef.detectChanges();
    } catch (e) {
        // The view may not exist yet or may already be destroyed.
    }
}

function fail(message, detail) {
    console.warn('[sisplay]', message, detail || '');
    that.error = true;
    that.loading = false;
    refresh();
}

function callWs(method, params, write) {
    var siteId = that.CoreSitesProvider.getCurrentSiteId();
    return that.CoreSitesProvider.getSite(siteId).then(function(site) {
        var presets = {getFromCache: false, saveToCache: false};
        return write ? site.write(method, params, presets) : site.read(method, params, presets);
    });
}

function newBatchId() {
    var id = '';
    for (var i = 0; i < 24; i++) {
        id += Math.floor(Math.random() * 16).toString(16);
    }
    return id;
}

function mergeIntervals(list) {
    var sorted = list.map(function(i) {
        return {start: i.start, end: i.end};
    }).sort(function(a, b) {
        return a.start - b.start;
    });
    var out = [];
    sorted.forEach(function(interval) {
        var last = out[out.length - 1];
        if (last && interval.start <= last.end) {
            last.end = Math.max(last.end, interval.end);
        } else {
            out.push(interval);
        }
    });
    return out;
}

function drawMap() {
    that.showmap = durationms > 0;
    that.segments = intervals.filter(function(i) {
        return i.end > i.start;
    }).map(function(i) {
        var from = Math.min(100, Math.max(0, i.start / durationms * 100));
        var to = Math.min(100, Math.max(0, i.end / durationms * 100));
        return {left: from, width: to - from};
    });
    refresh();
}

function addSegment(startms, endms) {
    var start = Math.floor(startms);
    var end = Math.ceil(endms);
    if (!(end > start)) {
        return;
    }
    position = end;
    var last = pending[pending.length - 1];
    if (last && start <= last.end + MERGE_GAP && start >= last.start) {
        last.end = Math.max(last.end, end);
        return;
    }
    pending.push({start: start, end: end});
}

function nextBatch() {
    if (inflight) {
        return inflight;
    }
    var segments = pending.splice(0, MAX_SEGMENTS).filter(function(s) {
        return s.end - s.start >= MIN_SEGMENT;
    });
    if (!segments.length) {
        return null;
    }
    inflight = {batchid: newBatchId(), segments: segments};
    return inflight;
}

// Sends what is pending. On failure the batch stays in flight and goes out again, with the same id, on the next cycle.
function flush() {
    var batch = nextBatch();
    if (!batch) {
        return Promise.resolve();
    }
    return callWs('mod_sisplay_save_progress', {
        cmid: cmid,
        batchid: batch.batchid,
        segments: batch.segments,
        positionms: Math.round(position)
    }, true).then(function() {
        inflight = null;
        drawMap();
    }).catch(function(e) {
        console.warn('[sisplay] save_progress failed, will retry', e);
    });
}

function startTimer() {
    if (!timer) {
        timer = setInterval(flush, SEND_INTERVAL);
    }
}

function stopTimer() {
    if (timer) {
        clearInterval(timer);
        timer = null;
    }
}

function credit(ms) {
    if (lastms !== null) {
        var delta = ms - lastms;
        var rate = adapter ? adapter.rate() : 1;
        if (delta > 0 && delta <= MAX_GAP * rate) {
            addSegment(lastms, ms);
            intervals = mergeIntervals(intervals.concat([{start: Math.round(lastms), end: Math.round(ms)}]));
            maxWatched = Math.max(maxWatched, ms);
        } else if (options.blockseek && ms > maxWatched + MAX_GAP && adapter) {
            adapter.seekTo(maxWatched);
            ms = maxWatched;
        }
    }
    lastms = ms;
}

var handlers = {
    onPlay: function(ms) {
        playing = true;
        lastms = ms;
        startTimer();
    },
    onTime: function(ms) {
        if (playing) {
            credit(ms);
        }
    },
    onPause: function(ms) {
        if (playing) {
            credit(ms);
        }
        playing = false;
        stopTimer();
        flush();
        drawMap();
    },
    onEnded: function(ms) {
        handlers.onPause(ms);
    },
    onSeeking: function(ms) {
        if (options.blockseek && ms > maxWatched + MAX_GAP && adapter) {
            adapter.seekTo(maxWatched);
            lastms = maxWatched;
            return;
        }
        lastms = ms;
    }
};

function loadScript(src, isReady) {
    if (isReady()) {
        return Promise.resolve();
    }
    return new Promise(function(resolve, reject) {
        // The bundles are UMD: hide the AMD loader so they set their global instead of registering a module.
        var previous = window.define;
        window.define = undefined;
        var script = document.createElement('script');
        script.src = src;
        script.async = true;
        script.onload = function() {
            window.define = previous;
            resolve();
        };
        script.onerror = function() {
            window.define = previous;
            reject(new Error('script load failed: ' + src));
        };
        document.head.appendChild(script);
    });
}

function waitFor(find, what) {
    return new Promise(function(resolve, reject) {
        var left = 100;
        (function poll() {
            var el = find();
            if (el) {
                resolve(el);
                return;
            }
            if (destroyed || --left <= 0) {
                reject(new Error('element not found: ' + what));
                return;
            }
            setTimeout(poll, 100);
        })();
    });
}

function setupMedia() {
    return waitFor(function() {
        return document.getElementById('mod-sisplay-media-' + cmid);
    }, 'video element').then(function(video) {
        var attach = Promise.resolve();
        if (options.sourcetype === 'link' && options.ishls) {
            // canPlayType is not reliable in the Android WebView: always use the packaged hls.js.
            attach = loadScript(options.libs.hls, function() {
                return !!window.Hls;
            }).then(function() {
                var hls = new window.Hls();
                hls.loadSource(options.mediaurl);
                hls.attachMedia(video);
                cleanups.push(function() {
                    hls.destroy();
                });
            });
        } else if (options.sourcetype === 'link') {
            video.src = options.mediaurl;
        }
        return attach.then(function() {
            video.addEventListener('play', function() {
                handlers.onPlay(video.currentTime * 1000);
            });
            video.addEventListener('pause', function() {
                handlers.onPause(video.currentTime * 1000);
            });
            video.addEventListener('ended', function() {
                handlers.onEnded(video.currentTime * 1000);
            });
            video.addEventListener('timeupdate', function() {
                handlers.onTime(video.currentTime * 1000);
            });
            video.addEventListener('seeking', function() {
                handlers.onSeeking(video.currentTime * 1000);
            });
            video.addEventListener('error', function() {
                fail(text('mediaerror'), video.error ? String(video.error.code) : text('unknown'));
            });
            if (!options.showcontrols) {
                video.addEventListener('click', function() {
                    return video.paused ? video.play() : video.pause();
                });
            }
            return {
                duration: function() {
                    return new Promise(function(resolve) {
                        if (isFinite(video.duration) && video.duration > 0) {
                            resolve(video.duration * 1000);
                            return;
                        }
                        video.addEventListener('loadedmetadata', function() {
                            resolve(isFinite(video.duration) ? video.duration * 1000 : 0);
                        }, {once: true});
                    });
                },
                seekTo: function(ms) {
                    video.currentTime = ms / 1000;
                },
                rate: function() {
                    return video.playbackRate || 1;
                }
            };
        });
    });
}

function loadYouTubeApi() {
    if (window.YT && window.YT.Player) {
        return Promise.resolve();
    }
    return new Promise(function(resolve, reject) {
        var previous = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = function() {
            if (previous) {
                previous();
            }
            resolve();
        };
        var script = document.createElement('script');
        script.src = YT_API_URL;
        script.onerror = function() {
            reject(new Error('script load failed: ' + YT_API_URL));
        };
        document.head.appendChild(script);
        setTimeout(function() {
            reject(new Error('YouTube API timeout'));
        }, 15000);
    });
}

function setupYouTube() {
    var id = 'mod-sisplay-yt-' + cmid;
    return Promise.all([loadYouTubeApi(), waitFor(function() {
        return document.getElementById(id);
    }, id)]).then(function() {
        return new Promise(function(resolve) {
            var poller = null;
            var player = new window.YT.Player(id, {
                videoId: options.reference,
                width: '100%',
                height: '100%',
                playerVars: {playsinline: 1, rel: 0, controls: options.showcontrols ? 1 : 0, origin: window.location.origin},
                events: {
                    onReady: function() {
                        resolve({
                            duration: function() {
                                return Promise.resolve(Math.round(player.getDuration() * 1000));
                            },
                            seekTo: function(ms) {
                                player.seekTo(ms / 1000, true);
                            },
                            rate: function() {
                                return player.getPlaybackRate() || 1;
                            }
                        });
                    },
                    onStateChange: function(event) {
                        var states = window.YT.PlayerState;
                        var now = player.getCurrentTime() * 1000;
                        if (event.data === states.PLAYING) {
                            handlers.onPlay(now);
                            if (!poller) {
                                poller = setInterval(function() {
                                    handlers.onTime(player.getCurrentTime() * 1000);
                                }, 500);
                            }
                            return;
                        }
                        if (poller) {
                            clearInterval(poller);
                            poller = null;
                        }
                        if (event.data === states.ENDED) {
                            handlers.onEnded(now);
                        } else if (event.data === states.PAUSED) {
                            handlers.onPause(now);
                        }
                    },
                    onError: function(event) {
                        fail(text('youtubeerror'), String(event.data));
                    }
                }
            });
            cleanups.push(function() {
                if (poller) {
                    clearInterval(poller);
                }
                try {
                    player.destroy();
                } catch (e) {
                    // Nothing to clean.
                }
            });
        });
    });
}

function setupVimeo() {
    var id = 'mod-sisplay-vimeo-' + cmid;
    return Promise.all([loadScript(options.libs.vimeo, function() {
        return !!(window.Vimeo && window.Vimeo.Player);
    }), waitFor(function() {
        return document.getElementById(id);
    }, id)]).then(function(results) {
        // An unlisted video needs its hash, which only the page URL form carries.
        var config = {playsinline: true, responsive: true, controls: !!options.showcontrols};
        if (options.hash) {
            config.url = 'https://vimeo.com/' + encodeURIComponent(options.reference) + '/' + encodeURIComponent(options.hash);
        } else {
            config.id = parseInt(options.reference, 10);
        }
        var player = new window.Vimeo.Player(results[1], config);
        var rate = 1;
        player.on('timeupdate', function(data) {
            handlers.onTime(data.seconds * 1000);
        });
        player.on('play', function(data) {
            handlers.onPlay(data.seconds * 1000);
        });
        player.on('pause', function(data) {
            handlers.onPause(data.seconds * 1000);
        });
        player.on('ended', function(data) {
            handlers.onEnded(data.seconds * 1000);
        });
        player.on('seeked', function(data) {
            handlers.onSeeking(data.seconds * 1000);
        });
        player.on('playbackratechange', function(data) {
            rate = data.playbackRate;
        });
        player.on('error', function(data) {
            fail(text('vimeoerror'), (data && (data.name || data.message)) || text('unknown'));
        });
        cleanups.push(function() {
            player.destroy();
        });
        return {
            duration: function() {
                return player.getDuration().then(function(seconds) {
                    return Math.round(seconds * 1000);
                });
            },
            seekTo: function(ms) {
                return player.setCurrentTime(ms / 1000);
            },
            rate: function() {
                return rate;
            }
        };
    });
}

function onVisibility() {
    if (document.hidden) {
        flush();
    }
}

function onCordovaPause() {
    flush();
}

// The app calls this overridden lifecycle hook when the page is left.
this.ngOnDestroy = function() {
    destroyed = true;
    document.removeEventListener('visibilitychange', onVisibility);
    document.removeEventListener('pause', onCordovaPause);
    stopTimer();
    if (playing) {
        handlers.onPause(position);
    } else {
        flush();
    }
    cleanups.forEach(function(fn) {
        fn();
    });
    cleanups = [];
};

function setupForType() {
    switch (options.sourcetype) {
        case 'upload':
        case 'link':
            return setupMedia();
        case 'youtube':
            return setupYouTube();
        case 'vimeo':
            return setupVimeo();
        default:
            return Promise.resolve(null);
    }
}

function init() {
    if (!options || !cmid) {
        // The activity has no usable source: the template shows no player.
        that.loading = false;
        refresh();
        return;
    }
    that.options = options;
    that.showmedia = options.sourcetype === 'upload' || options.sourcetype === 'link';
    that.showyoutube = options.sourcetype === 'youtube';
    that.showvimeo = options.sourcetype === 'vimeo';
    that.showembed = options.sourcetype === 'embed';
    document.addEventListener('visibilitychange', onVisibility);
    document.addEventListener('pause', onCordovaPause);

    callWs('mod_sisplay_get_state', {cmid: cmid}, false).then(function(state) {
        intervals = mergeIntervals(state.intervals || []);
        durationms = state.durationms || 0;
        maxWatched = intervals.reduce(function(max, i) {
            return Math.max(max, i.end);
        }, 0);
        that.loading = false;
        drawMap();
        return setupForType().then(function(result) {
            adapter = result;
            if (!adapter) {
                return null;
            }
            return adapter.duration().then(function(measured) {
                if (!(measured > 0)) {
                    return null;
                }
                var work = Promise.resolve();
                if (!(durationms > 0)) {
                    durationms = measured;
                    drawMap();
                }
                if (options.canset && options.durationstate !== 'verified') {
                    work = callWs('mod_sisplay_set_duration', {cmid: cmid, durationms: Math.round(measured)}, true)
                        .then(function(res) {
                            durationms = res.durationms;
                            drawMap();
                        });
                }
                return work.then(function() {
                    if (state.positionms > 0 && state.positionms < durationms - END_MARGIN) {
                        adapter.seekTo(state.positionms);
                    }
                });
            });
        });
    }).catch(function(e) {
        fail(text('startfailed'), e && e.message ? e.message : String(e));
    });
}

init();
