import { AjaxHelper } from 'CoreHome';

export interface CompliancePolicy {
  id: string;
  title: string;
  description: string;
}

export async function fetchCompliancePolicies(): Promise<CompliancePolicy[]> {
  return AjaxHelper.fetch<CompliancePolicy[]>(
    {
      method: 'PrivacyManager.getCompliancePolicies',
    },
    {
      createErrorNotification: false,
    },
  );
}
