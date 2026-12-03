// SmsChat.getContext result, with every list and object the UI reads present.
export function normalizeContext(ctx) {
  const c = ctx || {};
  const lockdown = c.lockdown || {};
  const allowed = Array.isArray(lockdown.allowed) ? lockdown.allowed : [];
  const shared = c.sharedWith || {};
  const viewer = c.viewer || {};
  return {
    ...c,
    contact: c.contact || {},
    phones: c.phones || [],
    allPhones: c.allPhones || [],
    recipient: c.recipient || null,
    lines: (c.lines || []).map((l) => ({ ...l, id: Number(l.id), numbers: l.numbers || [] })),
    blockers: c.blockers || [],
    canSms: !!c.canSms,
    optOut: c.optOut || null,
    sharedWith: {
      count: Number(shared.count) || 0,
      visible: (shared.visible || []).map((v) => ({ ...v, id: Number(v.id) })),
    },
    maxChars: Number(c.maxChars) || 460,
    lockdown: {
      ...lockdown,
      active: !!lockdown.active,
      environment: lockdown.environment || '',
      allowed,
      allowedCount: Number(lockdown.allowedCount ?? allowed.length) || 0,
    },
    canFilter: c.canFilter !== false,
    // contactId is compared with message senderContactId values (numbers).
    viewer: { ...viewer, contactId: viewer.contactId === null || viewer.contactId === undefined ? null : Number(viewer.contactId) },
  };
}

// Lines that get a filter chip: only lines with numbers can be told apart.
export function chipLines(ctx) {
  return ctx.canFilter ? ctx.lines.filter((l) => l.numbers.length > 0) : [];
}

// The composer's send line: the user's remembered choice when it is still a
// line, else the default line, else the first.
export function pickLine(ctx, remembered) {
  if (remembered !== null && ctx.lines.some((l) => l.id === remembered)) return remembered;
  const line = ctx.lines.find((l) => l.isDefault) || ctx.lines[0];
  return line ? line.id : null;
}
