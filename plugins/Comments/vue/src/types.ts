/*!
 * Matomo - free/libre analytics platform
 *
 * @link    https://matomo.org
 * @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

export interface ContentPart {
  type: 'text'|'link'|'mention';
  text: string;
  url?: string;
  login?: string;
}

export interface CommentAuthor {
  login: string;
  name: string;
  initials: string;
  isDeleted: boolean;
}

export interface Reaction {
  code: string;
  emoji: string;
  count: number;
  reacted: boolean;
  /** the first ones (at most 10) */
  users: string[];
  /** how many more reacted */
  others: number;
}

export interface EmbedRef {
  index: number;
  type: 'kpi'|'table';
}

export interface Comment {
  id: number;
  parentId: number|null;
  author: CommentAuthor;
  isOwn: boolean;
  isDeleted: boolean;
  canEdit: boolean;
  canDelete: boolean;
  canReact: boolean;
  canReply: boolean;
  createdAt: string;
  /** the date and time in the website's timezone */
  createdAtLabel: string;
  updatedAt: string|null;
  updatedAtLabel: string|null;
  contentParts: ContentPart[];
  text: string|null;
  embeds: EmbedRef[];
  reactions: Reaction[];
  replies: Comment[];
}

export interface Thread {
  total: number;
  watching: boolean;
  sort: 'oldest'|'newest';
  comments: Comment[];
  hasMore: boolean;
  nextCursor: number|null;
}

export interface MentionableUser {
  login: string;
  name: string;
}

export interface EmbeddableReport {
  uniqueId: string;
  name: string;
  category: string;
  subcategory: string;
  type: 'kpi'|'table';
  metrics: { id: string, name: string }[];
}

export interface EmbeddableReports {
  /** the periods enabled in Matomo's UI */
  periods: string[];
  /** the longest date range that can be attached, in days */
  maxRangeDays: number;
  reports: EmbeddableReport[];
}

export interface CommentLocation {
  found: boolean;
  idComment?: number;
  topLevelId?: number;
  /** the cursor of the page listing the comment (0: the first page) */
  after?: number;
}

/** what is sent to the server for a new attached report */
export interface EmbedInput {
  report: string;
  metric: string;
  period: string;
  date: string;
  segment: string;
  limit?: number;
}

/** an attached report in the composer, before posting */
export interface PendingEmbed extends EmbedInput {
  label: string;
  type: 'kpi'|'table';
}

export interface EmbedDefaults {
  period?: string;
  date?: string;
  segment?: string;
}

export interface EmbedData {
  available: boolean;
  type?: 'kpi'|'table';
  reportName?: string;
  category?: string;
  metric?: string;
  metricName?: string;
  dimensionName?: string;
  periodLabel?: string;
  limit?: number|null;
  reportUrl?: string;
  value?: string;
  change?: string|null;
  changeDirection?: 'up'|'down'|'flat'|null;
  sparkline?: QueryParameters;
  rows?: { label: string, value: string }[];
}

/** what identifies a conversation */
export interface ThreadReference {
  siteId: number;
  referenceType: string;
  referenceId: string;
}
