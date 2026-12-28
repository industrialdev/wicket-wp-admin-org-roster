/**
 * Wizard landing screen — AORM-4.14.
 *
 * Entry point for the Roster Upload tab. Presents two primary paths:
 *
 *   Add Individual  — navigates to the individual-add form (AORM-5).
 *   Bulk Upload     — navigates to the CSV file-upload step (AORM-6).
 *
 * @param {{
 *   goToStep: (step: string) => void,
 *   orgUuid: string,
 *   membershipUuid: string,
 * }} props
 */

import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

export default function WizardLanding( { goToStep } ) {
	const uploads = window.aormContext?.memberUploads;
	const showIndividual = uploads?.individual !== false;
	const showBulk = uploads?.bulkCsv !== false;

	return (
		<div className="aorm-wizard-landing">
			<h2 className="aorm-wizard-landing__title">
				{ __( 'Add Members to Roster', 'wicket-aorm' ) }
			</h2>
			<p className="aorm-wizard-landing__description">
				{ __(
					'Choose how you would like to add members to this roster.',
					'wicket-aorm'
				) }
			</p>

			<div className="aorm-wizard-landing__paths">
				{ ! showIndividual && ! showBulk && (
					<p className="aorm-wizard-landing__disabled">
						{ __(
							'Member uploads are disabled in the Roster Settings.',
							'wicket-aorm'
						) }
					</p>
				) }
				{ /* --- Individual add path (AORM-5) --- */ }
				{ showIndividual && (
				<div className="aorm-wizard-landing__path">
					<h3 className="aorm-wizard-landing__path-title">
						{ __( 'Add Individual', 'wicket-aorm' ) }
					</h3>
					<p className="aorm-wizard-landing__path-description">
						{ __(
							'Add a single member by entering their details manually.',
							'wicket-aorm'
						) }
					</p>
					<Button
						variant="secondary"
						onClick={ () => goToStep( 'individual-form' ) }
					>
						{ __( 'Add Individual', 'wicket-aorm' ) }
					</Button>
				</div>
				) }

				{ /* --- Bulk upload path (AORM-6 – 9) --- */ }
				{ showBulk && (
				<div className="aorm-wizard-landing__path aorm-wizard-landing__path--bulk">
					<h3 className="aorm-wizard-landing__path-title">
						{ __( 'Bulk Upload', 'wicket-aorm' ) }
					</h3>
					<p className="aorm-wizard-landing__path-description">
						{ __(
							'Upload a CSV file to add multiple members at once.',
							'wicket-aorm'
						) }
					</p>
					<div className="aorm-wizard-landing__path-actions">
						<Button
							variant="primary"
							onClick={ () => goToStep( 'upload-file' ) }
						>
							{ __( 'Upload CSV', 'wicket-aorm' ) }
						</Button>

						{ /* Template download button — mirrors UploadFileStep's templateDownloadUrl (AORM-6.3) */ }
						{ window.aormContext?.templateDownloadUrl && (
							<Button
								variant="tertiary"
								href={ window.aormContext.templateDownloadUrl }
								download="roster-template.csv"
							>
								{ __( 'Download CSV template', 'wicket-aorm' ) }
							</Button>
						) }
					</div>
				</div>
				) }
			</div>
		</div>
	);
}
