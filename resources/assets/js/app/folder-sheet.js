'use strict';

/** A day kept as 2026-11-30, read day first: 30/11/2026. */
export const dayText = (day) => (/^\d{4}-\d{2}-\d{2}$/.test(day || '') ? day.split('-').reverse().join('/') : (day || ''));

/** The calendar of Portia gives a day as seconds at midnight UTC: the day it is, and back. */
export const dayOfStamp = (stamp) => (stamp ? new Date(Number(stamp) * 1000).toISOString().slice(0, 10) : '');
export const stampOfDay = (day) => (/^\d{4}-\d{2}-\d{2}$/.test(day || '') ? Date.parse(`${day}T00:00:00Z`) / 1000 : null);
